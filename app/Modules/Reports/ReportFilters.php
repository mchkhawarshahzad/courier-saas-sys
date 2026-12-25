<?php

namespace App\Modules\Reports;

use App\Core\Support\Period;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentFilters;
use Illuminate\Database\Eloquent\Builder;

/** Who is asking, for which days, and narrowed to what. The dashboard and every report start from here. */
final class ReportFilters
{
    public const MAX_DAYS = 366;

    private readonly ?int $branchId;

    private readonly ?int $serviceId;

    private readonly ?int $merchantId;

    /** @param  array<string, string>  $values */
    public function __construct(public readonly User $user, public readonly Period $period, public readonly array $values = [])
    {
        $id = fn (Builder $query, string $key) => ($values[$key] ?? '') === '' ? null : (int) $query->where('ulid', $values[$key])->value('id');
        $this->branchId = $id(Branch::query()->visibleTo($user), 'branch');
        $this->serviceId = $id(ServiceType::query(), 'service');
        $this->merchantId = $id(Merchant::query()->visibleTo($user), 'merchant');
    }

    /** @param  array<string, string>  $values  from, to, branch, service, merchant */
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

    /** @return Builder<Shipment> everything this person may see within branch, service and merchant, for any time */
    public function shipments(): Builder
    {
        return Shipment::query()->visibleTo($this->user)
            ->when($this->serviceId !== null, fn ($q) => $q->where('service_type_id', $this->serviceId))
            ->when($this->merchantId !== null, fn ($q) => $q->where('merchant_id', $this->merchantId))
            ->when($this->branchId !== null, fn ($q) => ShipmentFilters::place($q, (int) $this->branchId, null));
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
