<?php

namespace App\Modules\Reports;

use App\Core\Support\Period;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentFilters;
use Illuminate\Database\Eloquent\Builder;

/** Who is asking, for which days, and narrowed to what. The dashboard and every report start from here. */
final class ReportFilters
{
    public const MAX_DAYS = 366;

    public readonly ?int $branchId;

    public readonly ?int $serviceId;

    public readonly ?int $merchantId;

    public readonly ?int $riderId;

    /** @param  array<string, string>  $values */
    public function __construct(public readonly User $user, public readonly Period $period, public readonly array $values = [])
    {
        $id = fn (Builder $query, string $key) => ($values[$key] ?? '') === '' ? null : (int) $query->where('ulid', $values[$key])->value('id');
        $this->branchId = $id(Branch::query()->visibleTo($user), 'branch');
        $this->serviceId = $id(ServiceType::query(), 'service');
        $this->merchantId = $id(Merchant::query()->visibleTo($user), 'merchant');
        $this->riderId = $user->type === UserType::Merchant ? null : $id(Rider::query()->visibleTo($user), 'rider');
    }

    /** @param  array<string, string>  $values  from, to, branch, service, merchant, rider */
    public static function make(User $user, array $values): self
    {
        $period = isset($values['from'], $values['to']) ? Period::between($values['from'], $values['to']) : Period::lastDays(30);

        return new self($user, $period, array_diff_key($values, ['from' => 1, 'to' => 1]));
    }

    /** @return array<string, string> enough to build the same filters again in a queue job */
    public function toArray(): array
    {
        return ['from' => $this->period->from->toDateString(), 'to' => $this->period->to->toDateString(), ...array_filter($this->values)];
    }

    /** @return Builder<Branch> */
    public function branches(): Builder
    {
        return Branch::query()->visibleTo($this->user)->when($this->branchId !== null, fn ($q) => $q->whereKey($this->branchId));
    }

    /** @return Builder<Merchant> */
    public function merchants(): Builder
    {
        return Merchant::query()->visibleTo($this->user)->when($this->merchantId !== null, fn ($q) => $q->whereKey($this->merchantId));
    }

    /** @return Builder<Shipment> everything this person may see within branch, service and merchant, for any time */
    public function shipments(): Builder
    {
        return Shipment::query()->visibleTo($this->user)
            ->when($this->serviceId !== null, fn ($q) => $q->where('service_type_id', $this->serviceId))
            ->when($this->merchantId !== null, fn ($q) => $q->where('merchant_id', $this->merchantId))
            ->when($this->branchId !== null, fn ($q) => ShipmentFilters::place($q, (int) $this->branchId, null));
    }

    /** @return Builder<Rider> the riders these figures are about */
    public function riders(): Builder
    {
        return Rider::query()->visibleTo($this->user)->when($this->riderId !== null, fn ($q) => $q->whereKey($this->riderId))
            ->when($this->branchId !== null, fn ($q) => $q->where('branch_id', $this->branchId));
    }

    /** @return Builder<DeliveryAttempt> what was tried at a door in the period, by riders and at the counter */
    public function attempts(): Builder
    {
        return $this->during(DeliveryAttempt::query(), 'delivery_attempts.occurred_at')
            ->when($this->riderId !== null, fn ($q) => $q->where('delivery_attempts.rider_id', $this->riderId))
            ->where(fn ($q) => $q->whereIn('delivery_attempts.shipment_id', $this->shipments()->select('shipments.id'))
                // A pickup closed by hand has no shipment yet, so it counts for its rider only.
                ->when($this->serviceId === null && $this->merchantId === null && $this->user->type !== UserType::Merchant, fn ($q) => $q->orWhere(fn ($q) => $q->whereNull('delivery_attempts.shipment_id')->whereIn('delivery_attempts.rider_id', $this->riders()->select('riders.id')))));
    }

    /** @return Builder<Shipment> booked in the period */
    public function booked(): Builder
    {
        return $this->during($this->shipments(), 'shipments.created_at');
    }

    /**
     * @template TBuilder of Builder|\Illuminate\Database\Query\Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function during($query, string $column)
    {
        [$from, $until] = $this->period->range();

        return $query->where($column, '>=', $from)->where($column, '<', $until);
    }
}
