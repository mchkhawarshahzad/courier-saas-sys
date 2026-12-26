<?php

namespace App\Modules\Carriers;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\TenantAddons;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Carriers\Models\CarrierPickup;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Customs\Customs;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Finance\Once;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\Partner;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Gives shipments to other carriers. What we are about to do is saved before the carrier is asked, so a lost answer
 * leaves a handover that says so, and never a second booking.
 */
class Handovers
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly BranchAccess $access,
        private readonly Customs $customs,
        private readonly ShipmentMoney $money,
        private readonly CarrierProgress $progress,
        private readonly TenantStorage $storage,
        private readonly AuditLogger $audit,
    ) {}

    /** Why this shipment cannot be handed over now, or null. */
    public function obstacle(Shipment $shipment, User $user): ?string
    {
        $branch = $this->from($shipment);
        $engaged = Engagements::of($shipment);

        try {
            $missing = Customs::needed($shipment) ? $this->customs->missing($shipment) : [];
        } catch (DomainRuleViolation $e) {
            return $e->getMessage();
        }

        return match (true) {
            ! in_array($shipment->category, [C::Booked, C::Facility], true) => __('Only a parcel that is booked or at one of your branches can be handed over.'),
            ! $branch || ! $this->access->sees($user, $branch->id) => __('This shipment is not at a branch you work with.'),
            $engaged !== null => __($engaged[0] === 'carrier' ? 'It is with a carrier already.' : 'It is on :number. Take it off there first.', ['number' => $engaged[1]]),
            $missing !== [] => __('Customs needs more first: :what.', ['what' => implode(', ', $missing)]),
            default => null,
        };
    }

    /**
     * @param  array{service?: ?string, service_name?: ?string, price?: ?string, currency?: ?string, number?: ?string}  $data  a number only for accounts by hand
     */
    public function book(User $user, Shipment $shipment, CarrierAccount $account, array $data): CarrierShipment
    {
        $byHand = ! $account->can('booking');

        if (! $account->is_active) {
            throw new DomainRuleViolation(__('Switch the account on first.'));
        }

        if (! TenantAddons::carrierOpen($this->context->tenantOrFail(), $account->carrier)) {
            throw new DomainRuleViolation(__('This carrier is an add-on. Add it to your subscription first.'));
        }

        if ($byHand && blank($data['number'] ?? null)) {
            throw new DomainRuleViolation(__('Enter the number the company gave you.'));
        }

        $handover = DB::transaction(function () use ($user, $shipment, $account, $data, $byHand) {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($why = $this->obstacle($locked, $user)) {
                throw new DomainRuleViolation($why);
            }

            if (! $this->money->due($locked, false)['total']->isZero() && $account->partner_id === null) {
                throw new DomainRuleViolation(__('The receiver pays at the door. Link this account to a partner first, so there is somebody who settles the cash with you.'));
            }

            if (! $this->money->due($locked, false)['total']->isZero() && ! $account->adapter()::CASH) {
                throw new DomainRuleViolation(__('The receiver pays at the door, and :name does not collect money for you.', ['name' => $account->name]));
            }

            if ($byHand && CarrierShipment::query()->where('account_id', $account->id)->where('number', $data['number'])->exists()) {
                throw new DomainRuleViolation(__('Another shipment has this number already.'));
            }

            if (! $byHand && blank($this->from($locked)->phone ?? $this->context->tenantOrFail()->phone)) {
                throw new DomainRuleViolation(__('Carriers ask for a telephone number of the sender. Add one to the branch first.'));
            }

            return CarrierShipment::create([
                'shipment_id' => $locked->id, 'account_id' => $account->id, 'partner_id' => $account->partner_id, 'branch_id' => $this->from($locked)?->id, 'user_id' => $user->id,
                'state' => $byHand ? 'booked' : 'booking', 'service' => $data['service'] ?? null, 'service_name' => $data['service_name'] ?? null, 'number' => $byHand ? $data['number'] : null,
                'price' => $data['price'] ?? null, 'currency' => filled($data['price'] ?? null) ? $data['currency'] : null, 'booked_at' => $byHand ? now() : null,
            ]);
        });
        $this->audit->record('carrier.handed_over', "Handed {$shipment->tracking_no} to {$account->name}", $shipment, [], ['carrier' => $account->name]);

        return $byHand ? $handover : $this->ask($handover);
    }

    /** Asks again with the same key, so a carrier that knows keys books once. */
    public function again(CarrierShipment $handover): CarrierShipment
    {
        if (! $handover->account->adapter()::REPEATS || CarrierShipment::query()->whereKey($handover->id)->where('state', 'unsure')->update(['state' => 'booking', 'updated_at' => now()]) === 0) {
            throw new DomainRuleViolation(__('This cannot be asked again. Load the page to see where it stands.'));
        }

        return $this->ask($handover->refresh());
    }

    /** A person looked at the carrier's own site: it is booked there under this number, or not at all. */
    public function found(User $user, CarrierShipment $handover, ?string $number): void
    {
        DB::transaction(function () use ($user, $handover, $number) {
            $h = $this->locked($handover, ['unsure']);

            if ($number !== null && CarrierShipment::query()->where('account_id', $h->account_id)->where('number', $number)->exists()) {
                throw new DomainRuleViolation(__('Another shipment has this number already.'));
            }

            $h->update($number === null ? ['state' => 'failed', 'problem' => __('Not booked there, checked by :name.', ['name' => $user->name]), 'ended_at' => now()] : ['state' => 'booked', 'number' => $number, 'problem' => null, 'booked_at' => now()]);
            $this->audit->record('carrier.checked', 'Checked an open booking at '.$h->account->name, $h->shipment, ['state' => 'unsure'], ['state' => $h->state, 'number' => $number]);
        });
    }

    public function label(CarrierShipment $handover): StoredFile
    {
        if ($handover->label) {
            return $handover->label;
        }

        return $this->keep($handover, $handover->account->adapter()->label($handover->account, (string) $handover->number));
    }

    private function keep(CarrierShipment $handover, string $label): StoredFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'label');

        try {
            file_put_contents($path, $label);
            $file = $this->storage->storeGenerated($path, 'pdf', 'carrier-labels', "{$handover->number}.pdf", 'application/pdf');
        } finally {
            @unlink($path);
        }

        $handover->update(['label_file_id' => $file->id]);

        return $file;
    }

    /** Asks the carrier to forget it. Some answer at once, others later through tracking. */
    public function cancel(User $user, CarrierShipment $handover, string $reason): void
    {
        $adapter = $handover->account->adapter();

        if ($handover->state !== 'booked' || $handover->left_at !== null) {
            throw new DomainRuleViolation(__('The carrier has the parcel already, so it can no longer be cancelled.'));
        }

        $answer = $handover->account->can('cancellation') ? $adapter->cancel($handover->account, (string) $handover->number, $reason, "{$handover->ulid}-cancel") : 'accepted';

        if ($answer === 'declined') {
            throw new DomainRuleViolation(__('The carrier does not cancel it.'));
        }

        DB::transaction(function () use ($handover, $answer, $reason, $user) {
            $h = $this->locked($handover, ['booked']);
            $h->update($answer === 'accepted' ? ['state' => 'cancelled', 'cancel_asked_at' => now(), 'ended_at' => now(), 'end_note' => $reason] : ['cancel_asked_at' => now(), 'end_note' => $reason]);
            $this->audit->record('carrier.cancelled', "Cancelled {$h->number} at {$h->account->name}", $h->shipment, [], ['reason' => $reason, 'answer' => $answer, 'by' => $user->name]);
        });
    }

    /** The parcel is back, lost, or goes another way: from now on we move it ourselves again. */
    public function end(User $user, CarrierShipment $handover, string $reason): void
    {
        DB::transaction(function () use ($user, $handover, $reason) {
            $h = $this->locked($handover, ['booked']);
            $h->update(['state' => 'done', 'ended_at' => now(), 'end_note' => $reason, 'problem' => null]);
            $this->audit->record('carrier.ended', "Took {$h->shipment->tracking_no} back from {$h->account->name}", $h->shipment, [], ['reason' => $reason, 'by' => $user->name]);
        });
    }

    /** The driver of the carrier has taken the parcel along. */
    public function leave(User $user, CarrierShipment $handover): void
    {
        $this->progress->report($handover, [['at' => now()->toIso8601String(), 'words' => __('Given to :name', ['name' => $handover->account->name]), 'group' => 'transit', 'place' => $handover->branch->city]], $user);
    }

    /** What the company told us by telephone or on paper. Only where the carrier has no tracking to ask. */
    public function typed(User $user, CarrierShipment $handover, string $group, string $words, string $at, ?string $place, ?string $recipient): void
    {
        if ($handover->account->can('tracking')) {
            throw new DomainRuleViolation(__('This carrier reports its progress itself.'));
        }

        $before = $handover->events()->count();
        $handover = $this->progress->report($handover, [['at' => $at, 'words' => $words, 'group' => $group, 'place' => $place, 'recipient' => $recipient]], $user);

        if ($handover->problem !== null) {
            throw new DomainRuleViolation($handover->problem);
        }

        if ($handover->events()->count() === $before) {
            throw new DomainRuleViolation(__('This was recorded already.'));
        }
    }

    public function pickup(User $user, CarrierAccount $account, Branch $branch, string $day, int $parcels, string $operationId): CarrierPickup
    {
        if (! $account->is_active || ! $account->can('pickup')) {
            throw new DomainRuleViolation(__('Pickups cannot be ordered from this account.'));
        }

        // Saved first: a lost answer stays visible as such.
        $pickup = Once::make(CarrierPickup::class, $operationId, fn () => CarrierPickup::create([
            'account_id' => $account->id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'wanted_on' => $day, 'parcels' => $parcels, 'state' => 'asking', 'operation_id' => $operationId,
        ]));

        if ($pickup->state !== 'asking') {
            return $pickup;
        }

        try {
            $waiting = CarrierShipment::query()->with('shipment.pieces')->where('account_id', $account->id)->where('branch_id', $branch->id)->where('state', 'booked')->whereNull('left_at')->limit(200)->get();
            $lots = $waiting->groupBy(fn ($h) => "{$h->service}|{$h->shipment->receiver_country}")->map(fn ($g) => ['service' => (string) $g[0]->service, 'country' => $g[0]->shipment->receiver_country, 'shipments' => $g->count(), 'parcels' => (int) $g->sum(fn ($h) => $h->shipment->piece_count), 'weight' => (float) $g->sum(fn ($h) => (float) $h->shipment->actual_weight)])->values()->all();
            $answer = $account->adapter()->pickup($account, ['date' => $day, 'parcels' => $parcels, 'shipments' => $waiting->pluck('number')->all(), 'lots' => $lots, 'waiting' => $waiting->map(fn ($h) => ['number' => (string) $h->number, 'service' => (string) $h->service, 'country' => $h->shipment->receiver_country, 'pieces' => $this->pieces($h->shipment)])->values()->all(), 'from' => $this->sender($branch)], $operationId);
            $pickup->update(['state' => 'asked', 'answer' => mb_substr($answer, 0, 300)]);
            $this->audit->record('carrier.pickup', "Ordered a pickup from {$account->name}", $branch, [], ['day' => $day, 'parcels' => $parcels]);
        } catch (CarrierError $e) {
            $pickup->update(['state' => $e->again ? 'asking' : 'refused', 'answer' => mb_substr($e->getMessage(), 0, 300)]);
        }

        return $pickup;
    }

    /** @return array<string, mixed> everything a carrier can want to know, from our branch to the receiver */
    public function parcel(Shipment $shipment, ?string $service = null): array
    {
        $branch = $this->from($shipment);
        $due = $this->money->due($shipment, false)['total'];
        $value = $shipment->money('declared_value');
        $declaration = Customs::needed($shipment) ? CustomsDeclaration::query()->where('shipment_id', $shipment->id)->with('items')->first() : null;

        return [
            ...($service === null ? [] : ['service' => $service]), 'order_ref' => $shipment->tracking_no, 'instructions' => $shipment->instructions, 'currency' => $shipment->currency,
            'sender' => $this->sender($branch ?? $shipment->origin),
            'receiver' => collect(['name', 'company', 'phone', 'email', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'])->mapWithKeys(fn ($k) => [$k => $shipment->getAttribute("receiver_{$k}")])->filter(filled(...))->all(),
            'pieces' => $this->pieces($shipment),
            ...($due->isZero() ? [] : ['cod_amount' => $due->amount()]), ...($value->isZero() ? [] : ['declared_value' => $value->amount()]),
            ...($declaration ? ['customs' => [
                ...$declaration->only('incoterm', 'reason', 'currency', 'invoice_number', 'sender_tax_number', 'receiver_tax_number', 'note'), 'invoice_date' => $declaration->invoice_date->toDateString(),
                'items' => $declaration->items->map(fn ($i) => $i->only('description', 'hs_code', 'origin', 'quantity', 'weight', 'unit_value'))->all(),
            ]] : []),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function pieces(Shipment $shipment): array
    {
        return $shipment->pieces->map(fn (ShipmentPiece $p) => array_filter($p->only(['weight', 'length', 'width', 'height', 'contents']), filled(...)))->values()->all();
    }

    public function from(Shipment $shipment): ?Branch
    {
        return $shipment->location ?? ($shipment->category === C::Booked ? $shipment->origin : null);
    }

    /** @return array<string, string> */
    private function sender(Branch $branch): array
    {
        $tenant = $this->context->tenantOrFail();

        return array_filter(['name' => $tenant->name, 'phone' => $branch->phone ?? $tenant->phone, 'email' => $branch->email, 'line1' => $branch->line1, 'line2' => $branch->line2, 'city' => $branch->city, 'state' => $branch->state, 'postal_code' => $branch->postal_code, 'country' => $branch->country], filled(...));
    }

    private function ask(CarrierShipment $handover): CarrierShipment
    {
        $account = $handover->account;

        try {
            $parcel = $this->parcel($handover->shipment, $handover->service);

            // The cash is asked for in the money of the partner, and we cannot turn it into another.
            if (isset($parcel['cod_amount']) && $handover->currency !== null && $handover->currency !== $handover->shipment->currency) {
                throw new CarrierError(__('This carrier works in :theirs, but the receiver pays in :ours.', ['theirs' => $handover->currency, 'ours' => $handover->shipment->currency]));
            }

            $answer = $account->adapter()->book($account, $parcel, $handover->ulid);
            $handover->update(['state' => 'booked', 'number' => $answer['number'], 'problem' => null, 'booked_at' => now(), ...(isset($answer['price']) ? ['price' => $answer['price']['amount'], 'currency' => $answer['price']['currency']] : [])]);
        } catch (Throwable $e) {
            $known = $e instanceof CarrierError;
            $known || report($e);
            // Only a clear no is a no.
            $handover->update(['state' => $known && ! $e->again ? 'failed' : 'unsure', 'problem' => mb_substr($known ? $e->getMessage() : __('The answer of the carrier could not be read.'), 0, 500), 'ended_at' => $known && ! $e->again ? now() : null]);

            return $handover;
        }

        if ($account->can('label')) {
            try {
                isset($answer['label']) ? $this->keep($handover, $answer['label']) : $this->label($handover);
            } catch (Throwable $e) {
                // It can be fetched again from the page.
                $e instanceof CarrierError || report($e);
            }
        }

        return $handover;
    }

    /** @param  list<string>  $states */
    private function locked(CarrierShipment $handover, array $states): CarrierShipment
    {
        $h = CarrierShipment::query()->lockForUpdate()->findOrFail($handover->id);

        return in_array($h->state, $states, true) ? $h : throw new DomainRuleViolation(__('Someone else has changed this in the meantime. Load the page again.'));
    }
}
