<?php

namespace App\Modules\Privacy;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Phone;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/** Finds, hands out and erases what a company knows about one person outside its own staff. */
class People
{
    public function __construct(private readonly TenantContext $context, private readonly ShipmentPrivacy $privacy, private readonly Retention $retention, private readonly AuditLogger $audit) {}

    public function find(?string $phone, ?string $email): Person
    {
        $phones = $this->phones($phone);
        $email = $email ? mb_strtolower(trim($email)) : null;
        $accounts = $phones || $email ? User::query()->whereIn('type', [UserType::Customer, UserType::Merchant])->whereNull('erased_at')
            ->where(fn ($q) => $q->when($email, fn ($q) => $q->orWhere('email', $email))->when($phones, fn ($q) => $q->orWhereIn(DB::raw("regexp_replace(phone, '[^0-9]', '')"), $phones)))->get()->all() : [];

        return new Person(array_values($accounts), $phones, $email);
    }

    /** @return list<string> 0300 1234567, +92 300 1234567 and 0092 300 1234567 are one number */
    private function phones(?string $phone): array
    {
        $typed = Person::digits((string) $phone);

        if (strlen($typed) < 6) {
            return [];
        }

        $country = $this->context->tenantOrFail()->country;
        $full = Phone::international($phone, $country);
        $all = [$typed];

        if ($full) {
            $parsed = PhoneNumberUtil::getInstance()->parse($full, $country);
            array_push($all, Person::digits($full), '00'.Person::digits($full), Person::digits(PhoneNumberUtil::getInstance()->format($parsed, PhoneNumberFormat::NATIONAL)));
        }

        return array_values(array_unique($all));
    }

    /** @return array{sent: int, received: int, addresses: int, messages: int, tickets: int} */
    public function counts(Person $person): array
    {
        return ['sent' => $this->sent($person)->count(), 'received' => $this->received($person)->count(), 'addresses' => $this->addresses($person)->count(), 'messages' => $this->messages($person)->count(), 'tickets' => $this->tickets($person)->count()];
    }

    /**
     * What must be finished first.
     *
     * @return list<string>
     */
    public function blockers(Person $person): array
    {
        $found = [];
        $count = fn (\Closure $which) => $which($this->sent($person))->count() + $which($this->received($person))->count();

        if ($n = $count(fn (Builder $q) => $q->whereNull('shipments.closed_at'))) {
            $found[] = trans_choice(':count shipment is still open|:count shipments are still open', $n);
        }

        $words = [
            'cash' => ':count shipment has cash that has not reached the company|:count shipments have cash that has not reached the company',
            'return' => ':count shipment has an open return|:count shipments have an open return',
            'claim' => ':count shipment has an open claim|:count shipments have an open claim',
        ];

        foreach ($this->privacy->blockers() as $key => $exists) {
            if ($n = $count(fn (Builder $q) => $q->whereExists($exists))) {
                $found[] = trans_choice($words[$key], $n);
            }
        }

        if ($n = $this->tickets($person)->where('state', '!=', 'closed')->count()) {
            $found[] = trans_choice(':count ticket is not closed|:count tickets are not closed', $n);
        }

        return $found;
    }

    /** @return array<string, mixed> everything held about the person, and nothing about others on the same shipment */
    public function export(Person $person): array
    {
        $side = fn (Builder $q, string $side) => $q->orderBy('shipments.id')->get(['tracking_no', 'order_ref', 'status', 'created_at', 'delivered_at', 'currency', 'total_amount', 'cod_amount', ...array_map(fn ($c) => "{$side}_{$c}", ['name', 'company', 'phone', 'email', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'])])->map(fn ($r) => (array) $r)->all();
        $received = (clone $this->received($person))->pluck('shipments.id');
        $tenant = $this->context->idOrFail();
        $rows = fn (Builder $q, array $columns) => $q->orderBy('id')->get($columns)->map(fn ($r) => (array) $r)->all();
        $tickets = $this->tickets($person)->orderBy('id')->get(['id', 'number', 'topic', 'subject', 'name', 'email', 'phone', 'state', 'created_at']);
        $texts = DB::table('ticket_messages')->where('tenant_id', $tenant)->whereIn('ticket_id', $tickets->pluck('id'))->where('is_internal', false)->orderBy('id')->get(['ticket_id', 'author', 'body', 'created_at'])->groupBy('ticket_id');
        $data = [
            'company' => $this->context->tenantOrFail()->name,
            'made_at' => now()->toIso8601String(),
            'accounts' => array_map(fn (User $u) => ['name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'type' => $u->type->value, 'language' => $u->locale, 'created_at' => $u->created_at?->toIso8601String(), 'last_sign_in' => $u->last_login_at?->toIso8601String()], $person->accounts),
            'address_book' => $person->accounts === [] ? [] : $rows($this->addresses($person), ['label', 'name', 'company', 'phone', 'email', 'line1', 'line2', 'city', 'state', 'postal_code', 'country', 'created_at']),
            'shipments_sent' => $side($this->sent($person), 'sender'),
            'shipments_received' => $side($this->received($person), 'receiver'),
            'deliveries' => $rows(DB::table('proofs_of_delivery')->where('tenant_id', $tenant)->whereIn('shipment_id', $received), ['recipient', 'relation', 'latitude', 'longitude', 'delivered_at']),
            'messages' => $rows($this->messages($person), ['channel', 'recipient', 'subject', 'body', 'state', 'created_at']),
            'tickets' => $tickets->map(fn ($t) => [...array_diff_key((array) $t, ['id' => 0]), 'messages' => ($texts[$t->id] ?? collect())->map(fn ($m) => array_diff_key((array) $m, ['ticket_id' => 0]))->values()->all()])->all(),
        ];
        $this->audit->record('privacy.exported', 'Handed out the data of one person', $person->accounts[0] ?? null);

        return $data;
    }

    public function erase(Person $person): void
    {
        // Again and under the locks of the accounts: something may have been booked since the page was opened.
        DB::transaction(function () use ($person) {
            User::query()->whereIn('id', $person->ids())->lockForUpdate()->get();

            if ($blockers = $this->blockers($person)) {
                throw new DomainRuleViolation(__('This is not possible yet: :reasons.', ['reasons' => implode(', ', $blockers)]));
            }

            foreach (['sender' => $this->sent($person), 'receiver' => $this->received($person)] as $side => $query) {
                foreach ($query->pluck('shipments.id')->chunk(200) as $ids) {
                    $this->privacy->erase(array_values($ids->all()), [$side]);
                }
            }

            foreach ($this->tickets($person)->pluck('id')->chunk(200) as $ids) {
                $this->retention->eraseTickets(array_values($ids->all()));
            }

            $this->messages($person)->delete();
            $gone = $this->addresses($person)->pluck('id');
            DB::table('addresses')->whereIn('id', $gone)->update(['label' => null, 'name' => ShipmentPrivacy::GONE, 'company' => null, 'phone' => '', 'email' => null, 'line1' => ShipmentPrivacy::GONE, 'line2' => null, 'postal_code' => null, 'is_active' => false, 'is_default' => false]);
            $this->log('Address', $gone->all());

            // Only that it happened. Who it was about is what had to go.
            $this->audit->record('privacy.erased', 'Erased the data of one person');

            foreach ($person->accounts as $account) {
                $this->close($account);
            }
        });
    }

    private function close(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('account_tokens')->where('tenant_id', $user->tenant_id)->where('account_type', 'user')->where('account_id', $user->id)->delete();

        foreach (['push_subscriptions', 'message_preferences', 'saved_filters'] as $table) {
            DB::table($table)->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->delete();
        }

        DB::table('users')->where('tenant_id', $user->tenant_id)->where('id', $user->id)->update([
            'name' => ShipmentPrivacy::GONE, 'email' => "erased-{$user->ulid}@example.invalid", 'phone' => null, 'password' => Hash::make(Str::random(60)), 'remember_token' => null, 'is_active' => false,
            'two_factor_secret' => null, 'two_factor_codes' => null, 'two_factor_at' => null, 'two_factor_step' => null, 'erased_at' => now(), 'updated_at' => now(),
        ]);
        $this->log('User', [$user->id]);
        DB::table('audit_logs')->where('tenant_id', $user->tenant_id)->where('actor_type', 'user')->where('actor_id', $user->id)->update(['actor_name' => ShipmentPrivacy::GONE, 'ip_address' => null, 'user_agent' => null]);
    }

    /** @param  array<int, int>  $ids */
    private function log(string $type, array $ids): void
    {
        DB::table('audit_logs')->where('tenant_id', $this->context->idOrFail())->where('subject_type', $type)->whereIn('subject_id', $ids)->update(['description' => ShipmentPrivacy::GONE, 'old_values' => null, 'new_values' => null]);
    }

    /** Parcels of a merchant are sent by the business, so its people are not looked for there. */
    private function sent(Person $person): Builder
    {
        return $this->shipments()->whereNull('shipments.merchant_id')->where('sender_name', '!=', ShipmentPrivacy::GONE)
            ->where(fn (Builder $q) => $this->matches($q->whereIn('customer_id', $person->ids()), $person, 'sender_phone', 'sender_email'));
    }

    private function received(Person $person): Builder
    {
        return $this->shipments()->where('receiver_name', '!=', ShipmentPrivacy::GONE)->where(fn (Builder $q) => $this->matches($q->whereRaw('0 = 1'), $person, 'receiver_phone', 'receiver_email'));
    }

    private function shipments(): Builder
    {
        return DB::table('shipments')->where('shipments.tenant_id', $this->context->idOrFail());
    }

    /** The address book of the person, and the person in the books of others. */
    private function addresses(Person $person): Builder
    {
        return DB::table('addresses')->where('tenant_id', $this->context->idOrFail())->where('name', '!=', ShipmentPrivacy::GONE)
            ->where(fn (Builder $q) => $this->matches($q->where(fn (Builder $q) => $q->whereNull('merchant_id')->whereIn('user_id', $person->ids())), $person, 'phone', 'email', fn (Builder $q) => $q->where('kind', 'recipient')));
    }

    private function messages(Person $person): Builder
    {
        return DB::table('messages')->where('tenant_id', $this->context->idOrFail())->where(fn (Builder $q) => $this->matches($q->whereIn('user_id', $person->ids()), $person, 'recipient', 'recipient'));
    }

    private function tickets(Person $person): Builder
    {
        return DB::table('tickets')->where('tenant_id', $this->context->idOrFail())->whereNull('erased_at')->where(fn (Builder $q) => $this->matches($q->whereIn('user_id', $person->ids()), $person, 'phone', 'email'));
    }

    /** @param  (\Closure(Builder): mixed)|null  $only */
    private function matches(Builder $query, Person $person, string $phone, string $email, ?\Closure $only = null): Builder
    {
        return $query
            ->when($person->phones, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->whereIn(DB::raw("regexp_replace({$phone}, '[^0-9]', '')"), $person->phones)->when($only, $only)))
            ->when($person->email, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->where($email, $person->email)->when($only, $only)));
    }
}
