<?php

namespace App\Modules\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketEvent;
use App\Modules\Support\Models\TicketStep;
use App\Modules\Support\Notifications\TicketNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A late ticket is brought to the people named in the rules, once for each step. */
class Escalation
{
    public function __construct(private readonly Tickets $tickets) {}

    public function run(): void
    {
        Ticket::query()->where('state', 'solved')->where('solved_at', '<', now()->subDays(Tickets::CLOSE_AFTER))->eachById(function (Ticket $t) {
            if (Ticket::query()->whereKey($t->id)->where('state', 'solved')->update(['state' => 'closed', 'closed_at' => now()]) === 1) {
                $this->tickets->event($t, 'closed', null);
            }
        });

        $clock = $this->tickets->clock();

        foreach (TicketStep::query()->with('role', 'user')->get() as $step) {
            $due = $step->about === 'answer' ? 'answer_due_at' : 'solve_due_at';
            Ticket::query()->where('state', 'open')->where($due, '<=', now())->when($step->about === 'answer', fn ($q) => $q->whereNull('answered_at'))->when($step->priority, fn ($q, $p) => $q->where('priority', $p))
                ->whereDoesntHave('events', fn ($q) => $q->where('ticket_step_id', $step->id))
                ->eachById(fn (Ticket $t) => $clock->add($t->getAttribute($due), (int) $step->after_minutes)->isPast() && $this->take($t, $step));
        }
    }

    private function take(Ticket $ticket, TicketStep $step): void
    {
        DB::transaction(function () use ($ticket, $step) {
            // Answered in this very moment, or taken by another worker.
            $t = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);

            if ($t->state !== 'open' || ($step->about === 'answer' && $t->answered_at !== null) || $t->events()->where('ticket_step_id', $step->id)->exists()) {
                return;
            }

            $people = $this->people($t, $step);
            TicketEvent::create(['ticket_id' => $t->id, 'kind' => 'escalated', 'ticket_step_id' => $step->id, 'data' => ['what' => $step->about, 'who' => $people->isEmpty() ? __('nobody, because no one with this role can see it') : ($step->role->name ?? $step->user?->name)]]);
            DB::afterCommit(fn () => $people->each(fn (User $u) => $u->notify(new TicketNotice($t->ulid, "Late: {$t->number}", $t->subject, 'We are late with '.TicketStep::ABOUT[$step->about].'. It was due '.($step->about === 'answer' ? $t->answer_due_at : $t->solve_due_at)->diffForHumans().'.'))));
        });
    }

    /** @return Collection<int, User> only those who may open it */
    private function people(Ticket $t, TicketStep $step): Collection
    {
        $people = $step->user_id ? User::query()->whereKey($step->user_id) : User::query()->whereHas('roles', fn ($q) => $q->whereKey($step->role_id));

        return $people->staff()->where('is_active', true)->get()->toBase()->filter(fn (User $u) => $u->hasPermission('tickets.view') && Ticket::query()->visibleTo($u)->whereKey($t->id)->exists())->values();
    }
}
