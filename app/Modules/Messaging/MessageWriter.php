<?php

namespace App\Modules\Messaging;

use App\Core\Money\Money;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Models\Happening;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\MessageText;
use App\Modules\Messaging\Models\PushSubscription;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Models\Claim;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Website\Site;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Decides who gets which message, and writes one row for each. Sending is the work of SendMessage. */
class MessageWriter
{
    /** @var array<string, bool>|null */
    private ?array $rules = null;

    /** @var array<int, Collection<int, User>> */
    private array $people = [];

    public function __construct(private readonly TenantContext $context, private readonly Channels $channels, private readonly Site $site) {}

    /** @param  Collection<int, Happening>  $happenings */
    public function write(Collection $happenings): void
    {
        $this->rules = null;
        $this->people = [];
        $shipments = Shipment::query()->with('merchant')->findMany($happenings->filter(fn ($h) => str_starts_with($h->kind, 'shipment.'))->pluck('subject_id')->unique()->all())->keyBy('id');

        foreach ($happenings as $h) {
            try {
                $this->happened($h, $shipments);
            } catch (QueryException $e) {
                throw $e;
            } catch (Throwable $e) {
                // One strange record must not keep all others waiting.
                report($e);
            }
        }
    }

    /** @param  Collection<int, Shipment>  $shipments */
    private function happened(Happening $h, Collection $shipments): void
    {
        match ($h->kind) {
            // Whoever books many at once gets a list, not a message for each.
            'shipment.booked' => ($h->data['many'] ?? 1) === 1 && isset($shipments[$h->subject_id]) ? $this->shipment($h, 'booking.confirmed', $shipments[$h->subject_id]) : null,
            'shipment.status_changed' => ($h->data['event'] ?? null) !== null && isset($shipments[$h->subject_id]) ? $this->shipment($h, $h->data['event'], $shipments[$h->subject_id]) : null,
            'shipment.late' => isset($shipments[$h->subject_id]) ? $this->shipment($h, 'shipment.late', $shipments[$h->subject_id], ['time' => $h->data['time'] ?? '–']) : null,
            'settlement.completed', 'invoice.issued', 'payment.received' => $this->finance($h),
            'ticket.received', 'ticket.answered' => $this->ticket($h, Ticket::query()->find($h->subject_id), ['text' => Str::limit((string) TicketMessage::query()->whereKey($h->data['message'] ?? 0)->where('is_internal', false)->value('body'), 1000)]),
            'claim.approved', 'claim.declined', 'claim.paid' => $this->claim($h),
            default => null,
        };
    }

    /**
     * The code for the door. It is not part of the row that stays.
     *
     * @return bool false when nothing can reach the receiver
     */
    public function code(Shipment $s, string $code): bool
    {
        $values = $this->values($s);
        $sent = false;

        foreach (['email', 'sms', 'whatsapp'] as $channel) {
            $sent = $this->one(null, 'delivery.code', 'receiver', $channel, null, $s->receiver_name, $s->getAttribute($channel === 'email' ? 'receiver_email' : 'receiver_phone'), $s->receiver_country, $values, null, $s, ['code' => $code]) || $sent;
        }

        return $sent;
    }

    /** @param  array<string, string|null>  $more */
    private function shipment(Happening $h, string $event, Shipment $s, array $more = []): void
    {
        $values = [...$this->values($s), ...$more];
        $link = '/track?n='.$s->tracking_no;

        if ($s->merchant_id !== null) {
            $this->users($h, $event, 'merchant', $this->team($s->merchant_id), $values, "/merchant/shipments/{$s->ulid}", $s, 'portal.shipments');
        } else {
            $booker = $s->booked_by ? User::query()->whereKey($s->booked_by)->where('type', UserType::Customer)->where('is_active', true)->first() : null;
            $booker
                ? $this->users($h, $event, 'sender', collect([$booker]), $values, "/account/shipments/{$s->ulid}", $s)
                : $this->stranger($h, $event, 'sender', $s, $values, $link);
        }

        // On the way back the receiver is the merchant, who has been told already.
        if ($s->relation !== 'return') {
            $this->stranger($h, $event, 'receiver', $s, $values, $link);
        }
    }

    /** @param  array<string, string|null>  $values */
    private function ticket(Happening $h, ?Ticket $t, array $values): void
    {
        if ($t === null) {
            return;
        }

        $tenant = $this->context->tenantOrFail();
        $asked = $t->user()->first();
        // A colleague reads it when the one who asked has left.
        $people = $asked?->is_active ? collect([$asked]) : ($t->merchant_id !== null ? $this->team($t->merchant_id) : collect());
        $path = match (true) {
            $t->merchant_id !== null && $asked?->type !== UserType::Customer => "/merchant/support/{$t->ulid}",
            $asked !== null => "/account/support/{$t->ulid}",
            default => "/ticket/{$t->ulid}/{$t->visitor_key}",
        };
        $values = ['number' => $t->number, 'subject' => $t->subject, 'company' => $tenant->name, 'link' => $tenant->url($path), ...$values];

        if ($t->merchant_id !== null && $asked?->type !== UserType::Customer) {
            $this->users($h, $h->kind, 'merchant', $people, $values, $path, null, 'portal.support');
        } elseif ($asked !== null) {
            $this->users($h, $h->kind, 'sender', $people, $values, $path, null);
        } else {
            foreach (['email', 'sms', 'whatsapp'] as $channel) {
                if ($this->isOn($h->kind, 'visitor', $channel)) {
                    $this->one($h, $h->kind, 'visitor', $channel, null, $t->name, $channel === 'email' ? $t->email : $t->phone, $tenant->country, $values, $path, null, locale: $t->locale);
                }
            }
        }
    }

    private function claim(Happening $h): void
    {
        $c = Claim::query()->with('ticket')->find($h->subject_id);
        $c && $this->ticket($h, $c->ticket, ['number' => $c->number, 'amount' => $c->money($c->approved === null ? 'claimed' : 'approved')->format(), 'text' => $c->note ?? '']);
    }

    private function finance(Happening $h): void
    {
        /** @var Settlement|Invoice|Payment|null $doc */
        $doc = match ($h->kind) {
            'settlement.completed' => Settlement::query()->find($h->subject_id),
            'invoice.issued' => Invoice::query()->find($h->subject_id),
            default => Payment::query()->find($h->subject_id),
        };

        if ($doc === null || $h->merchant_id === null) {
            return;
        }

        [$amount, $date, $url] = match (true) {
            $doc instanceof Settlement => [$doc->net, $doc->completed_at ?? now(), "/merchant/settlements/{$doc->ulid}"],
            $doc instanceof Invoice => [$doc->total, $doc->issued_on, "/merchant/invoices/{$doc->ulid}"],
            default => [$doc->amount, $doc->received_on, '/merchant/money'],
        };
        $this->users($h, $h->kind, 'merchant', $this->team($h->merchant_id), [
            'number' => $doc->number, 'amount' => Money::of($amount, $doc->currency)->format(), 'date' => $date->toDateString(), 'company' => $this->context->tenantOrFail()->name, 'link' => $this->context->tenantOrFail()->url($url),
        ], $url, null, 'portal.finance');
    }

    /**
     * @param  Collection<int, User>  $people
     * @param  array<string, string|null>  $values
     */
    private function users(Happening $h, string $event, string $audience, Collection $people, array $values, string $url, ?Shipment $s, ?string $permission = null): void
    {
        foreach ($people as $user) {
            if ($permission !== null && ! $user->hasPermission($permission)) {
                continue;
            }

            foreach (array_keys(EventCatalogue::CHANNELS) as $channel) {
                if ($this->wants($user, $event, $audience, $channel)) {
                    $this->one($h, $event, $audience, $channel, $user, $user->name, $channel === 'email' ? $user->email : (in_array($channel, ['sms', 'whatsapp'], true) ? $user->phone : (string) $user->id), $this->context->tenantOrFail()->country, $values, $url, $s);
                }
            }
        }
    }

    /** @param  array<string, string|null>  $values */
    private function stranger(Happening $h, string $event, string $audience, Shipment $s, array $values, string $url): void
    {
        foreach (['email', 'sms', 'whatsapp'] as $channel) {
            if ($this->isOn($event, $audience, $channel)) {
                $this->one($h, $event, $audience, $channel, null, $s->getAttribute("{$audience}_name"), $s->getAttribute($audience.($channel === 'email' ? '_email' : '_phone')), $s->getAttribute("{$audience}_country"), $values, $url, $s);
            }
        }
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  array<string, string>  $secrets  filled in at the last moment and never stored
     */
    private function one(?Happening $h, string $event, string $audience, string $channel, ?User $user, string $name, ?string $address, string $country, array $values, ?string $url, ?Shipment $s, array $secrets = [], ?string $locale = null): bool
    {
        $address = match ($channel) {
            'email' => $address ? mb_strtolower(trim($address)) : null,
            'sms', 'whatsapp' => Phone::international($address, $country),
            default => $address,
        };

        if ($address === null || ! $this->channels->has($channel)) {
            return false;
        }

        if ($channel === 'push' && PushSubscription::query()->where('user_id', $user?->id)->doesntExist()) {
            return false;
        }

        $locale = isset($this->site->locales()[$locale]) ? $locale : $this->locale($user);
        $text = $this->text($event, $audience, $channel, $locale);

        // WhatsApp only takes texts that Meta has approved, by their name.
        if ($channel === 'whatsapp' && ! filled($text['subject'])) {
            return false;
        }

        // Someone without an account who asked for silence. The code is needed to get the parcel at all.
        if ($user === null && $event !== 'delivery.code' && DB::table('message_optouts')->where('tenant_id', $this->context->idOrFail())->where('channel', $channel)->where('address', $address)->exists()) {
            return false;
        }

        $values = ['name' => $name, ...$values];
        $row = [
            'happening_id' => $h?->id, 'channel' => $channel, 'recipient' => $address, 'audience' => $audience, 'event' => $event, 'user_id' => $user?->id, 'shipment_id' => $s?->id, 'locale' => $locale,
            'subject' => $channel === 'whatsapp' ? $text['subject'] : (in_array($channel, ['sms'], true) ? null : mb_substr(EventCatalogue::fill((string) $text['subject'], $values), 0, 191)),
            'body' => EventCatalogue::fill($text['body'], $values), 'url' => $url,
            'values' => $channel === 'whatsapp' ? array_map(fn ($f) => $secrets !== [] && $f === 'code' ? '{code}' : (string) ($values[$f] ?? '–'), EventCatalogue::fields($text['body'])) : null,
            ...($channel === 'inbox' ? ['state' => 'sent', 'sent_at' => now()] : ['next_at' => now()->addMinutes(10)]),
        ];

        if ($h !== null && Message::query()->where(array_intersect_key($row, array_flip(['happening_id', 'channel', 'recipient', 'audience'])))->exists()) {
            return true;
        }

        $message = Message::create($row);

        if ($channel !== 'inbox') {
            DB::afterCommit(fn () => SendMessage::dispatch($message->id, 0, $secrets));
        }

        return true;
    }

    /** @return array{subject: ?string, body: string} */
    public function text(string $event, string $audience, string $channel, string $locale): array
    {
        $own = MessageText::query()->where(compact('event', 'audience', 'channel', 'locale'))->first();

        return $own ? ['subject' => $own->subject, 'body' => $own->body] : $this->standard($event, $audience, $channel, $locale);
    }

    /** @return array{subject: ?string, body: string} */
    public function standard(string $event, string $audience, string $channel, string $locale): array
    {
        $text = EventCatalogue::all()[$event]['to'][$audience];

        return ['subject' => $channel === 'whatsapp' ? null : __($text['subject'], [], $locale), 'body' => __($text['body'], [], $locale)];
    }

    public function isOn(string $event, string $audience, string $channel): bool
    {
        $this->rules ??= DB::table('message_rules')->where('tenant_id', $this->context->idOrFail())->get()->mapWithKeys(fn ($r) => ["{$r->event}|{$r->audience}|{$r->channel}" => (bool) $r->is_on])->all();

        return $this->rules["{$event}|{$audience}|{$channel}"] ?? in_array($channel, EventCatalogue::all()[$event]['to'][$audience]['on'] ?? [], true);
    }

    /** The person's own choice, and without one that of the company. */
    public function wants(User $user, string $event, string $audience, string $channel): bool
    {
        return isset(EventCatalogue::all()[$event]['to'][$audience])
            && (bool) ($user->choices()[$event.'|'.$channel] ?? $this->isOn($event, $audience, $channel));
    }

    /** @return Collection<int, User> people of a merchant who can sign in */
    private function team(int $merchant): Collection
    {
        return $this->people[$merchant] ??= User::query()->people()->with('roles.permissions')->where('type', UserType::Merchant)->where('merchant_id', $merchant)->where('is_active', true)->whereNotNull('password')->get()->toBase();
    }

    private function locale(?User $user): string
    {
        $offered = $this->site->locales();

        return isset($offered[$user?->locale]) ? (string) $user->locale : $this->site->settings()->default_locale;
    }

    /** @return array<string, string|null> */
    private function values(Shipment $s): array
    {
        $tenant = $this->context->tenantOrFail();

        return [
            'number' => $s->tracking_no, 'reference' => $s->order_ref ?? '–', 'sender' => $s->sender_company ?? $s->sender_name, 'receiver' => $s->receiver_name, 'city' => $s->receiver_city,
            'amount' => $s->dueOnDelivery()->format(), 'company' => $tenant->name, 'link' => $tenant->url('/track?n='.$s->tracking_no),
        ];
    }
}
