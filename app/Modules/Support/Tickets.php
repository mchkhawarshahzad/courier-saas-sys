<?php

namespace App\Modules\Support;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\WorkingTime;
use App\Modules\Finance\Numbers;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Happenings;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Models\ClosedDay;
use App\Modules\Support\Models\SupportSettings;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketEvent;
use App\Modules\Support\Models\TicketFile;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Models\TicketPolicy;
use App\Modules\Support\Notifications\TicketNotice;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Questions and complaints: what is said, who takes care, and how much time is left. */
class Tickets
{
    /** A ticket nobody came back to is closed after this many days. */
    public const CLOSE_AFTER = 7;

    public function __construct(private readonly TenantContext $context, private readonly Numbers $numbers, private readonly TenantStorage $storage, private readonly Happenings $happenings) {}

    /**
     * @param  array{topic: string, subject: string, body: string, source: string, name?: string, email?: ?string, phone?: ?string, locale?: string, priority?: string, files?: list<UploadedFile>, merchant_id?: ?int}  $data  a merchant only when staff write for one
     * @param  User|null  $for  whom it is about, when that person has an account
     * @param  User|null  $by  a member of staff who writes it down for somebody
     */
    public function open(array $data, ?User $for, ?Shipment $shipment = null, ?User $by = null, ?Ticket $follows = null): Ticket
    {
        return DB::transaction(function () use ($data, $for, $shipment, $by, $follows) {
            $priority = $data['priority'] ?? ($data['topic'] === 'complaint' ? 'high' : 'normal');
            [$answer, $solve] = TicketPolicy::all_()[$priority];
            $clock = $this->clock();
            $ticket = Ticket::create([
                'number' => $this->numbers->next('ticket'), 'source' => $data['source'], 'merchant_id' => $for->merchant_id ?? $data['merchant_id'] ?? null, 'user_id' => $for?->id, 'name' => $for->name ?? $data['name'] ?? '', 'email' => $for->email ?? $data['email'] ?? null, 'phone' => $data['phone'] ?? $for?->phone,
                'locale' => $for->locale ?? $data['locale'] ?? app()->getLocale(), 'visitor_key' => $for || ($data['merchant_id'] ?? null) ? null : Str::random(40), 'shipment_id' => $shipment?->id, 'follows_id' => $follows?->id, 'topic' => $data['topic'], 'subject' => $data['subject'], 'priority' => $priority, 'state' => 'open',
                'answer_due_at' => $clock->add(now(), $answer), 'solve_due_at' => $clock->add(now(), $solve), 'last_message_at' => now(), 'assignee_id' => $by?->id,
            ]);
            $this->write($ticket, $data['body'], $data['files'] ?? [], $by ?? $for, $by !== null, false);

            // The link is the only way back for somebody without an account.
            if ($ticket->visitor_key !== null && $ticket->email !== null) {
                $this->happenings->add('ticket.received', null, $ticket->id);
            }

            return $ticket;
        });
    }

    /** @param  list<UploadedFile>  $files */
    public function customerAnswers(Ticket $ticket, ?User $user, string $body, array $files): Ticket
    {
        return DB::transaction(function () use ($ticket, $user, $body, $files) {
            $t = $this->locked($ticket);

            if ($t->state === 'closed') {
                // The old one stays as it was. The new one leads back to it.
                $next = $this->open(['topic' => $t->topic, 'subject' => $t->subject, 'body' => $body, 'source' => $t->source, 'name' => $t->name, 'email' => $t->email, 'phone' => $t->phone, 'locale' => $t->locale, 'files' => $files, 'merchant_id' => $t->merchant_id], $user, $t->shipment, null, $t);
                $t->assignee_id && $next->update(['assignee_id' => $t->assignee_id]);

                return $next;
            }

            $this->write($t, $body, $files, $user, false, false);
            $this->resume($t);
            DB::afterCommit(fn () => $this->tell($t, 'The customer wrote', $body));

            return $t;
        });
    }

    /** @param  list<UploadedFile>  $files */
    public function staffAnswers(Ticket $ticket, User $user, string $body, array $files, string $then): void
    {
        DB::transaction(function () use ($ticket, $user, $body, $files, $then) {
            $t = $this->locked($ticket);
            $this->assertNotClosed($t);
            $this->write($t, $body, $files, $user, true, false);
            $t->answered_at ??= now();
            $t->assignee_id ??= $user->id;
            $this->to($t, $then, $user);
            $this->happenings->add('ticket.answered', $t->merchant_id, $t->id, ['message' => $t->messages()->reorder()->latest('id')->value('id')]);
        });
    }

    /** @param  list<UploadedFile>  $files */
    public function note(Ticket $ticket, User $user, string $body, array $files): void
    {
        DB::transaction(function () use ($ticket, $user, $body, $files) {
            $t = $this->locked($ticket);
            $this->write($t, $body, $files, $user, true, true);

            if ($t->assignee_id !== null && $t->assignee_id !== $user->id) {
                DB::afterCommit(fn () => $this->tell($t, "{$user->name} left a note", $body));
            }
        });
    }

    public function move(Ticket $ticket, User $user, string $state): void
    {
        DB::transaction(function () use ($ticket, $user, $state) {
            $t = $this->locked($ticket);
            $this->assertNotClosed($t);
            $this->to($t, $state, $user);
        });
    }

    public function assign(Ticket $ticket, User $by, ?User $to): void
    {
        DB::transaction(function () use ($ticket, $by, $to) {
            $t = $this->locked($ticket);

            if ($t->assignee_id === $to?->id) {
                return;
            }

            if ($to !== null && (! $to->is_active || ! $to->hasPermission('tickets.answer'))) {
                throw new DomainRuleViolation(__(':name cannot answer tickets.', ['name' => $to->name]));
            }

            $t->update(['assignee_id' => $to?->id]);
            $this->event($t, 'assigned', $by, ['to' => $to?->name]);

            if ($to !== null && $to->id !== $by->id) {
                DB::afterCommit(fn () => $this->tell($t->refresh(), "{$by->name} gave you a ticket", (string) $t->messages()->value('body')));
            }
        });
    }

    /** The time already used counts for the new priority too. */
    public function prioritise(Ticket $ticket, User $by, string $priority): void
    {
        DB::transaction(function () use ($ticket, $by, $priority) {
            $t = $this->locked($ticket);

            if ($t->priority !== $priority) {
                $t->priority = $priority;
                $this->event($t, 'priority', $by, ['to' => $priority]);
                $this->count($t);
                $t->save();
            }
        });
    }

    /** @param  array<string, string|null>  $data */
    public function event(Ticket $ticket, string $kind, ?User $user, array $data = []): void
    {
        TicketEvent::create(['ticket_id' => $ticket->id, 'user_id' => $user?->id, 'kind' => $kind, 'data' => $data ?: null]);
    }

    public function clock(): WorkingTime
    {
        $closed = ClosedDay::query()->where('day', '>=', now()->subYear()->toDateString())->get()->map(fn (ClosedDay $d) => $d->day->toDateString())->all();

        return new WorkingTime($this->context->tenantOrFail()->timezone, SupportSettings::query()->first()?->working_hours, array_values($closed));
    }

    private function to(Ticket $t, string $state, ?User $user): void
    {
        if ($state === 'open') {
            $this->resume($t, $user);
        } else {
            $state === 'solved' && $t->state !== 'solved' && $this->event($t, 'solved', $user);
            $t->fill(['state' => $state, 'paused_at' => $t->paused_at ?? now(), 'solved_at' => $state === 'solved' ? ($t->solved_at ?? now()) : null]);
        }

        $t->save();
    }

    /** The company has work with it again, so the clock goes on. */
    private function resume(Ticket $t, ?User $user = null): void
    {
        $t->state === 'solved' && $this->event($t, 'reopened', $user);

        if ($t->paused_at !== null) {
            $t->paused_minutes += $this->clock()->between($t->paused_at, now());
        }

        $t->fill(['state' => 'open', 'paused_at' => null, 'solved_at' => null]);
        $this->count($t);
        $t->save();
    }

    private function count(Ticket $t): void
    {
        [$answer, $solve] = TicketPolicy::all_()[$t->priority];
        $clock = $this->clock();
        $t->answered_at ?? $t->answer_due_at = $clock->add($t->created_at, $answer);
        $t->solve_due_at = $clock->add($t->created_at, $solve + $t->paused_minutes);
    }

    /** @param  list<UploadedFile>  $files */
    private function write(Ticket $t, string $body, array $files, ?User $user, bool $staff, bool $internal): void
    {
        $message = TicketMessage::create(['ticket_id' => $t->id, 'user_id' => $user?->id, 'author' => $user->name ?? $t->name, 'is_staff' => $staff, 'is_internal' => $internal, 'body' => $body]);

        foreach ($files as $file) {
            TicketFile::create(['ticket_message_id' => $message->id, 'stored_file_id' => $this->storage->store($file, 'tickets')->id]);
        }

        $t->last_message_at = now();
        $t->save();
    }

    /** Tells the person who takes care of it. */
    private function tell(Ticket $t, string $what, string $body): void
    {
        $to = $t->assignee()->first();

        if ($to?->is_active) {
            $to->notify(new TicketNotice($t->ulid, "{$what}: {$t->number}", $t->subject, Str::limit($body, 600)));
        }
    }

    private function locked(Ticket $ticket): Ticket
    {
        return Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
    }

    private function assertNotClosed(Ticket $t): void
    {
        if ($t->state === 'closed') {
            throw new DomainRuleViolation(__('This ticket is closed. Open a new one instead.'));
        }
    }
}
