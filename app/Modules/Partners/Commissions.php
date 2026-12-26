<?php

namespace App\Modules\Partners;

use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Posting;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Partners\Models\CommissionEntry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerAgreement;
use App\Modules\Pricing\Quoter;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** What a partner earns with a shipment, posted when it happens. Always called with the shipment locked. */
class Commissions
{
    public function __construct(private readonly Ledger $ledger, private readonly TenantContext $context) {}

    /** The shipment has its new status already. */
    public function moved(Shipment $shipment, C $from, ShipmentEvent $event): void
    {
        if ($event->kind === 'correction' && $from === C::Delivered) {
            $this->undo($shipment, 'delivery');
            $this->undo($shipment, 'revenue');
        }

        if ($shipment->category === C::Cancelled) {
            $this->undo($shipment, 'booking');
        } elseif (ShipmentMoney::accepted($shipment->status, $shipment->category) && ($from === C::Cancelled || ! $this->acceptedBefore($shipment, $event))) {
            $this->earn($shipment, 'booking', $shipment->origin_branch_id);
        }

        if ($shipment->category === C::Delivered) {
            $carrier = CarrierShipment::query()->with('partner')->where('open_shipment', $shipment->id)->first();

            // Whoever brought it to the door earns that. A carrier without a partner sends invoices instead.
            if ($carrier) {
                $carrier->partner && $this->credit($carrier->partner, $shipment, 'delivery', $carrier->branch_id);
            } else {
                $this->earn($shipment, 'delivery', $shipment->destination_branch_id ?? $shipment->origin_branch_id);
            }

            $this->earn($shipment, 'revenue', $shipment->origin_branch_id);
        }
    }

    /** A parcel is accepted once: the agreement of that day decides, not one that began while the parcel was under way. */
    private function acceptedBefore(Shipment $shipment, ShipmentEvent $event): bool
    {
        return ShipmentEvent::query()->where('shipment_id', $shipment->id)->where('id', '<', $event->id)->where('kind', '!=', 'note')->get(['to_status', 'category'])
            ->contains(fn (ShipmentEvent $e) => ShipmentMoney::accepted($e->to_status, $e->category));
    }

    private function earn(Shipment $shipment, string $event, ?int $branch): void
    {
        $partner = $branch === null ? null : Branch::query()->whereKey($branch)->value('partner_id');

        if ($partner !== null) {
            $this->credit(Partner::query()->findOrFail($partner), $shipment, $event, $branch);
        }
    }

    public function credit(Partner $partner, Shipment $shipment, string $event, ?int $branch = null): void
    {
        if (! $partner->is_active || CommissionEntry::query()->where('live_shipment', $shipment->id)->where('event', $event)->exists()) {
            return;
        }

        $today = $this->ledger->today();
        $rule = PartnerAgreement::query()->where('partner_id', $partner->id)->on($today)->first()?->rules()->where('event', $event)
            ->where(fn ($q) => $q->whereNull('service_type_id')->orWhere('service_type_id', $shipment->service_type_id))->reorder()->orderByRaw('service_type_id IS NULL')->first();

        if (! $rule) {
            return;
        }

        $base = $this->base($shipment, $event);
        $amount = $rule->type === 'fixed' ? Money::of($rule->value, $this->context->tenantOrFail()->currency) : Quoter::round(BigDecimal::of($base->amount())->multipliedBy($rule->value)->dividedBy(100, 8, RoundingMode::HalfUp), $base->currency);

        if ($amount->isZero()) {
            return;
        }

        $entry = CommissionEntry::create([
            'partner_id' => $partner->id, 'rule_id' => $rule->id, 'shipment_id' => $shipment->id, 'branch_id' => $branch, 'event' => $event,
            'currency' => $amount->currency, 'base' => $rule->type === 'fixed' ? '0' : $base->amount(), 'amount' => $amount->amount(), 'earned_on' => $today,
        ]);
        $this->post($entry, $shipment, "Commission of {$partner->name} for {$shipment->tracking_no}");
    }

    public function undo(Shipment $shipment, string $event): void
    {
        $entry = CommissionEntry::query()->where('live_shipment', $shipment->id)->where('event', $event)->lockForUpdate()->first();

        if (! $entry) {
            return;
        }

        $entry->update(['is_reversed' => true]);
        $back = CommissionEntry::create([
            ...$entry->only('partner_id', 'rule_id', 'shipment_id', 'branch_id', 'event', 'currency', 'base'), 'amount' => Money::zero($entry->currency)->minus($entry->money())->amount(),
            'earned_on' => $this->ledger->today(), 'reversal_of_id' => $entry->id,
        ]);
        $this->post($back, $shipment, "Commission taken back for {$shipment->tracking_no}");
    }

    private function post(CommissionEntry $entry, Shipment $shipment, string $text): void
    {
        $this->ledger->post((new Posting('commission', $entry->id, 'earned', $text))
            ->debit('partner_commission', $entry->money(), null, $entry->branch_id, $shipment->service_type_id)
            ->credit('partner_payable', $entry->money(), ['partner', $entry->partner_id]));
    }

    /** Freight after discounts for booking and delivery; every charge for the share of revenue. Never tax. */
    private function base(Shipment $shipment, string $event): Money
    {
        $sum = (string) $shipment->charges()->when($event === 'revenue', fn ($q) => $q->where('kind', '!=', 'tax'), fn ($q) => $q->whereIn('kind', ['freight', 'discount', 'promotion']))->sum('amount');

        return Money::of($sum, $shipment->currency);
    }
}
