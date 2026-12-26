<?php

namespace App\Modules\Finance;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Finance\Models\RiderEarning;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Partners\Models\Partner;
use App\Modules\Pricing\PriceBook;
use App\Modules\Pricing\Quoter;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Tenancy\TenantContext;

/** What a shipment costs and brings in, posted when it happens. Always called with the shipment locked. */
class ShipmentMoney
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Credit $credit,
        private readonly Quoter $quoter,
        private readonly TenantContext $context,
    ) {}

    /**
     * Holds the price of new bookings against the prepaid balance or the credit limit of their merchant.
     *
     * A return is always possible: what the balance does not cover is owed.
     *
     * @param  iterable<Shipment>  $shipments
     */
    public function booked(iterable $shipments, bool $return = false): void
    {
        $onAccount = collect($shipments)->where('payment_method', 'account')->groupBy('merchant_id')->sortKeys();

        foreach ($onAccount as $merchantId => $of) {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($merchantId);

            if ($merchant->billing_type === 'prepaid') {
                $of->each(fn (Shipment $s) => $return && $this->ledger->balance('merchant_credit', $s->currency, $merchant->id, lock: true)->minus($s->money('total_amount'))->isNegative() ? null : $this->reserve($s));
            } elseif (! $return) {
                $this->credit->assertWithin($merchant);
            }
        }
    }

    /** @param  array{holder?: ?Holder, remarks?: ?string}  $details  the shipment has its new status already */
    public function moved(Shipment $shipment, C $from, ShipmentEvent $event, User $user, array $details): void
    {
        $category = $shipment->category;

        if ($category === C::Cancelled) {
            $this->cancelled($shipment, $user);

            return;
        }

        if ($event->kind === 'correction') {
            $this->reopened($shipment, $from, $user);
        }

        if ($category === C::Held || $category === C::Lost) {
            return;
        }

        if (self::accepted($shipment->status, $category)) {
            $this->accept($shipment, $event, $user, $details);
        } elseif ($event->kind === 'correction' && $shipment->payment_method === 'account' && $shipment->merchant?->billing_type === 'prepaid' && ! $shipment->is_reserved) {
            $this->reserve($shipment);
        }

        if ($category === C::Returned) {
            $this->returned($shipment);
        }
    }

    /**
     * What must be paid when the parcel is handed over.
     *
     * @return array{cod: Money, charges: Money, return: Money, return_tax: Money, total: Money}
     */
    public function due(Shipment $shipment, bool $back): array
    {
        $zero = Money::zero($shipment->currency);
        $cod = $back ? $zero : $shipment->money('cod_amount');
        $charges = $shipment->payment_method === 'receiver_pays' && ! ($back && $shipment->merchant_id) ? $shipment->money('total_amount') : $zero;
        $return = $tax = $zero;

        // A sender without an account pays for the way back when collecting the parcel.
        if ($shipment->merchant_id === null && ($back || $shipment->relation === 'reverse')) {
            $open = ShipmentReturn::query()->where(fn ($q) => $back ? $q->where('shipment_id', $shipment->id)->where('kind', '!=', 'reverse') : $q->where('reverse_shipment_id', $shipment->id))
                ->whereIn('status', ['authorised', 'completed'])->latest('id')->first();
            $return = Money::of($open->charge ?? '0', $shipment->currency);
            $tax = $this->taxOn($shipment, $return);
        }

        return ['cod' => $cod, 'charges' => $charges, 'return' => $return, 'return_tax' => $tax, 'total' => $cod->plus($charges)->plus($return)->plus($tax)];
    }

    /**
     * Money taken at the door or the counter, and the rider's pay for it.
     *
     * @param  array{cod: Money, charges: Money, return: Money, return_tax: Money, total: Money}  $due
     */
    public function handedOver(Shipment $shipment, array $due, Money $collected, bool $back, User $user, ?Rider $rider, ?Branch $branch, ?Partner $partner = null): void
    {
        $charges = $due['charges']->plus($due['return'])->plus($due['return_tax']);

        if (! $collected->isZero()) {
            if ($collected->minus($charges)->isNegative()) {
                throw new DomainRuleViolation(__('The delivery charges of :amount are paid first, also when only some pieces are taken.', ['amount' => $charges->format()]));
            }

            $this->collect($shipment, $back ? 'return' : 'delivery', $collected->minus($charges), $due['charges'], $user, $rider, $branch, $due['return'], $due['return_tax'], $partner);
        } elseif (! $charges->isZero()) {
            throw new DomainRuleViolation(__('The delivery charges of :amount are paid first, also when only some pieces are taken.', ['amount' => $charges->format()]));
        }

        if ($rider && ! $back) {
            $this->earn($rider, $shipment, 'delivery');
        }
    }

    /** Commission of a rider, when the company pays one. */
    public function earn(Rider $rider, Shipment $shipment, string $kind): void
    {
        $base = $this->context->tenantOrFail()->currency;
        $amount = Money::of($kind === 'delivery' ? $rider->pay_per_delivery : $rider->pay_per_pickup, $base);

        if ($amount->isZero() || RiderEarning::query()->where('live_shipment', $shipment->id)->where('kind', $kind)->exists()) {
            return;
        }

        $earning = RiderEarning::create(['rider_id' => $rider->id, 'shipment_id' => $shipment->id, 'kind' => $kind, 'currency' => $base, 'amount' => $amount->amount(), 'earned_at' => now()]);
        $this->ledger->post((new Posting('earning', $earning->id, 'earned', "Commission for {$shipment->tracking_no}"))
            ->debit('rider_commission', $amount, null, $rider->branch_id, $shipment->service_type_id)->credit('rider_pay', $amount, ['rider', $rider->id]));
    }

    /** The charge of a return whose way back is a shipment of its own. */
    public function returnCompleted(ShipmentReturn $return): void
    {
        $shipment = $return->reverse;

        if ($shipment?->merchant_id !== null) {
            $this->chargeReturn($shipment, $return);
        }
    }

    /** The tax a company adds to an amount of this shipment, on the day it is charged. */
    public function taxOn(Shipment $shipment, Money $net): Money
    {
        if ($net->isZero()) {
            return $net;
        }

        $scope = $shipment->sender_country === $shipment->receiver_country ? 'domestic' : 'international';

        return array_reduce($this->quoter->taxes(new PriceBook($this->context), $scope, $shipment->receiver_country, $net->amount(), $net->currency), fn (Money $sum, array $tax) => $sum->plus($tax[1]), Money::zero($net->currency));
    }

    /** Adds the income side of a charge. */
    public static function income(Posting $posting, Shipment $shipment, Money $net, Money $tax, bool $return = false): Posting
    {
        return $posting->credit($return ? 'return_income' : 'shipping_income', $net, null, $shipment->origin_branch_id, $shipment->service_type_id)->credit('tax_payable', $tax);
    }

    /** Whether the company has the parcel, or had it. From then on its service is owed. */
    public static function accepted(string $status, C $category): bool
    {
        return $status === 'picked_up' || ! in_array($category, [C::Booked, C::Pickup, C::Cancelled, C::Held, C::Lost], true);
    }

    public function chargeShipping(Shipment $shipment): void
    {
        if (MerchantCharge::query()->where('live_shipment', $shipment->id)->where('kind', 'shipping')->exists()) {
            return;
        }

        [$net, $tax] = $this->price($shipment);
        $this->charge($shipment, 'shipping', "{$shipment->tracking_no}, {$shipment->service->name}", $net, $tax);
    }

    /** @param  array{holder?: ?Holder}  $details */
    private function accept(Shipment $shipment, ShipmentEvent $event, User $user, array $details): void
    {
        if ($shipment->money('total_amount')->isZero()) {
            return;
        }

        if ($shipment->payment_method === 'account' && $shipment->merchant_id !== null) {
            $this->chargeShipping($shipment);

            return;
        }

        if ($shipment->payment_method !== 'sender_cash' || CashCollection::query()->where('live_shipment', $shipment->id)->where('kind', 'sender')->exists()) {
            return;
        }

        // Only once: at the first acceptance, or again after the money was given back.
        $before = ShipmentEvent::query()->where('shipment_id', $shipment->id)->where('id', '<', $event->id)
            ->where(fn ($q) => $q->where('to_status', 'picked_up')->orWhereNotIn('category', [C::Booked, C::Pickup, C::Cancelled, C::Held, C::Lost]))->exists();

        if ($before && CashCollection::query()->where('shipment_id', $shipment->id)->where('kind', 'sender')->doesntExist()) {
            return;
        }

        $holder = $details['holder'] ?? null;
        $rider = $shipment->status === 'picked_up' ? Rider::query()->where('user_id', $holder?->type === 'person' ? $holder->id : $user->id)->first() : null;
        $this->collect($shipment, 'sender', Money::zero($shipment->currency), $shipment->money('total_amount'), $user, $rider, $event->branch ?? $shipment->origin);
    }

    private function returned(Shipment $shipment): void
    {
        if ($shipment->merchant_id === null) {
            return;
        }

        // The receiver was to pay and did not.
        if ($shipment->payment_method === 'receiver_pays' && ! $shipment->money('total_amount')->isZero() && CashCollection::query()->where('live_shipment', $shipment->id)->where('kind', 'delivery')->doesntExist()) {
            $this->chargeShipping($shipment);
        }

        $return = ShipmentReturn::query()->where('shipment_id', $shipment->id)->where('kind', '!=', 'reverse')->where('status', 'completed')->latest('id')->first();

        if ($return) {
            $this->chargeReturn($shipment, $return);
        }
    }

    private function chargeReturn(Shipment $shipment, ShipmentReturn $return): void
    {
        $net = Money::of($return->charge ?? '0', $shipment->currency);

        if (! $net->isZero() && MerchantCharge::query()->where('live_shipment', $shipment->id)->where('kind', 'return')->doesntExist()) {
            $this->charge($shipment, 'return', "{$shipment->tracking_no}, return {$return->number}", $net, $this->taxOn($shipment, $net));
        }
    }

    private function charge(Shipment $shipment, string $kind, string $description, Money $net, Money $tax): void
    {
        $merchant = Merchant::query()->lockForUpdate()->findOrFail($shipment->merchant_id);
        $total = $net->plus($tax);
        $party = ['merchant', $merchant->id];
        $reserved = $kind === 'shipping' && $shipment->is_reserved;
        // A prepaid merchant whose balance is too low for a return owes the amount instead.
        $prepaid = $reserved || ($merchant->billing_type === 'prepaid' && ! $this->ledger->balance('merchant_credit', $shipment->currency, $merchant->id, lock: true)->minus($total)->isNegative());
        $charge = MerchantCharge::create([
            'merchant_id' => $merchant->id, 'shipment_id' => $shipment->id, 'kind' => $kind, 'description' => mb_substr($description, 0, 191), 'currency' => $shipment->currency,
            'net' => $net->amount(), 'tax' => $tax->amount(), 'amount' => $total->amount(), 'is_prepaid' => $prepaid, 'charged_on' => $this->ledger->today(),
        ]);
        $this->ledger->post(self::income((new Posting('charge', $charge->id, 'charged', "Charge for {$description}"))
            ->debit($reserved ? 'reserved' : ($prepaid ? 'merchant_credit' : 'uninvoiced'), $total, $party), $shipment, $net, $tax, $kind === 'return'));

        if ($reserved) {
            $shipment->update(['is_reserved' => false]);
        }
    }

    private function undoCharge(Shipment $shipment, string $kind, User $user): void
    {
        $charge = MerchantCharge::query()->where('live_shipment', $shipment->id)->where('kind', $kind)->lockForUpdate()->first();

        if (! $charge) {
            return;
        }

        if ($item = $charge->settled()->with('settlement')->first()) {
            if ($item->settlement->status === 'prepared') {
                throw new DomainRuleViolation(__('The charge of this shipment is in the settlement :number. Discard that first.', ['number' => $item->settlement->number]));
            }
        }

        if ($charge->invoice_id !== null) {
            app(Invoicing::class)->creditCharge($charge, $user, __('Shipment :number changed', ['number' => $shipment->tracking_no]));
            $charge->update(['is_reversed' => true]);

            return;
        }

        $charge->update(['is_reversed' => true]);
        $posting = (new Posting('charge', $charge->id, 'undone', "Charge taken back for {$shipment->tracking_no}"))->credit($charge->is_prepaid ? 'merchant_credit' : 'uninvoiced', $charge->money('amount'), ['merchant', $charge->merchant_id]);
        $zero = Money::zero($charge->currency);
        $this->ledger->post(self::income($posting, $shipment, $zero->minus($charge->money('net')), $zero->minus($charge->money('tax')), $kind === 'return'));
    }

    private function collect(Shipment $shipment, string $kind, Money $cod, Money $charges, User $user, ?Rider $rider, ?Branch $branch, ?Money $return = null, ?Money $returnTax = null, ?Partner $partner = null): void
    {
        $zero = Money::zero($shipment->currency);
        $branch = $rider ? $rider->branch : ($branch ?? $shipment->location ?? $shipment->destination ?? $shipment->origin);
        $extra = ($return ?? $zero)->plus($returnTax ?? $zero);
        $amount = $cod->plus($charges)->plus($extra);

        if ($amount->isZero()) {
            return;
        }

        $collection = CashCollection::create([
            'shipment_id' => $shipment->id, 'kind' => $kind, 'merchant_id' => $shipment->merchant_id, 'rider_id' => $rider?->id, 'partner_id' => $partner?->id, 'branch_id' => $branch->id, 'currency' => $shipment->currency,
            'cod_amount' => $cod->amount(), 'charge_amount' => $charges->plus($extra)->amount(), 'amount' => $amount->amount(), 'state' => $partner ? 'partner' : ($rider ? 'rider' : 'branch'), 'collected_by' => $user->id, 'collected_at' => now(),
        ]);
        $posting = (new Posting('collection', $collection->id, 'collected', "Cash for {$shipment->tracking_no}"))
            ->debit($partner ? 'partner_cash' : ($rider ? 'rider_cash' : 'branch_cash'), $amount, $partner ? ['partner', $partner->id] : ($rider ? ['rider', $rider->id] : ['branch', $branch->id]))
            ->credit('cod_payable', $cod, self::owner($shipment));

        if (! $charges->isZero()) {
            [$net, $tax] = $this->price($shipment);
            self::income($posting, $shipment, $net, $tax);
        }

        if (! $extra->isZero()) {
            self::income($posting, $shipment, $return, $returnTax, true);
        }

        $this->ledger->post($posting);
    }

    /** Whoever holds the money gives it back. */
    private function undoCollection(Shipment $shipment, string $kind): void
    {
        $collection = CashCollection::query()->with('handover', 'remittance', 'statement')->where('live_shipment', $shipment->id)->where('kind', $kind)->lockForUpdate()->first();

        if (! $collection) {
            return;
        }

        $settled = $collection->settled()->with('settlement')->first()?->settlement->number ?? $collection->payout()->value('number');
        $busy = match (true) {
            $settled !== null => $settled,
            $collection->partner_statement_id !== null => $collection->statement->number ?? '',
            $collection->state === 'handed' => $collection->handover->number,
            $kind !== 'sender' && in_array($collection->state, ['transit', 'reconciled'], true) => $collection->remittance->number ?? '',
            default => null,
        };

        if ($busy !== null) {
            throw new DomainRuleViolation(__('The cash of this shipment has moved on (:number), so this cannot be undone here. Correct the amount in the settlement instead.', ['number' => $busy]));
        }

        $posted = JournalEntry::query()->with('lines.account')->where('source_type', 'collection')->where('source_id', $collection->id)->where('purpose', 'collected')->firstOrFail();
        $posting = new Posting('collection', $collection->id, 'undone', "Cash given back for {$shipment->tracking_no}");
        [$account, $party] = match ($collection->state) {
            'rider' => ['rider_cash', ['rider', (int) $collection->rider_id]],
            'partner' => ['partner_cash', ['partner', (int) $collection->partner_id]],
            default => ['branch_cash', ['branch', $collection->branch_id]],
        };
        $posting->credit($account, $collection->money('amount'), $party);

        foreach ($posted->lines->filter(fn ($l) => $l->currency === $collection->currency && ! $l->account->isDebit()) as $line) {
            $posting->debit($line->account, Money::of($line->credit, $line->currency), $line->party_type ? [$line->party_type, (int) $line->party_id] : null, $line->branch_id, $line->service_type_id);
        }

        $collection->update(['state' => 'reversed']);
        $this->ledger->post($posting);
    }

    private function cancelled(Shipment $shipment, User $user): void
    {
        if ($shipment->is_reserved) {
            $shipment->update(['is_reserved' => false]);
            $total = $shipment->money('total_amount');
            $party = ['merchant', $shipment->merchant_id];
            $this->ledger->post((new Posting('shipment', $shipment->id, 'release'.$this->round($shipment, 'release'), "Released for {$shipment->tracking_no}"))->debit('reserved', $total, $party)->credit('merchant_credit', $total, $party));
        }

        $this->undoCharge($shipment, 'shipping', $user);
        $this->undoCollection($shipment, 'sender');
    }

    private function reopened(Shipment $shipment, C $from, User $user): void
    {
        if ($from === C::Delivered) {
            $this->undoCollection($shipment, 'delivery');
            $this->undoEarning($shipment, 'delivery');
        }

        if ($from === C::Returned) {
            $this->undoCollection($shipment, 'return');
            $this->undoCharge($shipment, 'return', $user);

            if ($shipment->payment_method === 'receiver_pays') {
                $this->undoCharge($shipment, 'shipping', $user);
            }
        }
    }

    private function undoEarning(Shipment $shipment, string $kind): void
    {
        $earning = RiderEarning::query()->where('live_shipment', $shipment->id)->where('kind', $kind)->lockForUpdate()->first();

        // Pay that has gone out already is set off against later pay: the balance may go below zero.
        if ($earning) {
            $earning->update(['is_reversed' => true]);
            $amount = Money::of($earning->amount, $earning->currency);
            $this->ledger->post((new Posting('earning', $earning->id, 'undone', "Commission taken back for {$shipment->tracking_no}"))
                ->debit('rider_pay', $amount, ['rider', $earning->rider_id])->credit('rider_commission', $amount, null, $earning->rider->branch_id, $shipment->service_type_id));
        }
    }

    private function reserve(Shipment $shipment): void
    {
        $total = $shipment->money('total_amount');

        if ($total->isZero()) {
            return;
        }

        $party = ['merchant', $shipment->merchant_id];
        $this->ledger->post((new Posting('shipment', $shipment->id, 'reserve'.$this->round($shipment, 'reserve'), "Reserved for {$shipment->tracking_no}"))->debit('merchant_credit', $total, $party)->credit('reserved', $total, $party));
        $shipment->update(['is_reserved' => true]);
    }

    /** Reserving can happen again after a cancelled shipment was reopened. */
    private function round(Shipment $shipment, string $purpose): string
    {
        $times = JournalEntry::query()->where('source_type', 'shipment')->where('source_id', $shipment->id)->where('purpose', 'like', $purpose.'%')->count();

        return $times === 0 ? '' : (string) ($times + 1);
    }

    /** @return array{0: Money, 1: Money} net and tax of the booked price */
    private function price(Shipment $shipment): array
    {
        $tax = Money::of((string) $shipment->charges()->where('kind', 'tax')->sum('amount'), $shipment->currency);

        return [$shipment->money('total_amount')->minus($tax), $tax];
    }

    /** @return array{0: string, 1: int} to whom collected money belongs */
    private static function owner(Shipment $shipment): array
    {
        return $shipment->merchant_id !== null ? ['merchant', (int) $shipment->merchant_id] : ['sender', $shipment->id];
    }
}
