<?php

namespace App\Modules\Shipments;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Pricing\BasicRate;
use App\Modules\Shipments\Models\ParcelCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Shipments\Models\ShipmentStatusRule;
use App\Modules\Shipments\Models\ShippingSettings;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Changes to how a company works. None of them touches shipments that are already booked. */
class OperationsSettings
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @return Collection<int, BasicRate> in the company's current currency, lightest slab first */
    public function rates(): Collection
    {
        return BasicRate::query()->where('currency', $this->context->tenantOrFail()->currency)->orderByRaw('weight_to IS NULL')->orderBy('weight_to')->get()->toBase();
    }

    /** @param  array<string, mixed>  $data */
    public function saveService(ServiceType $service, array $data): ServiceType
    {
        $new = ! $service->exists;
        $service->fill($data)->save();
        $new ? $this->audit->record('service.created', "Added the service {$service->name}", $service)
            : $this->audit->recordChanges('service.updated', "Updated the service {$service->name}", $service);

        return $service;
    }

    /** @param  list<array{weight_to?: ?string, amount: string, per_extra_kg?: ?string}>  $slabs */
    public function saveRates(ServiceType $service, string $scope, array $slabs): void
    {
        $open = array_filter($slabs, fn ($s) => blank($s['weight_to'] ?? null));
        $weights = array_map(fn ($s) => (string) BigDecimal::of($s['weight_to'])->toScale(3), array_filter($slabs, fn ($s) => filled($s['weight_to'] ?? null)));

        if (count($open) > 1) {
            throw new DomainRuleViolation(__('Only one row can be without an upper weight.'));
        }

        if (count(array_unique($weights)) !== count($weights)) {
            throw new DomainRuleViolation(__('Two rows have the same weight.'));
        }

        if (array_filter($slabs, fn ($s) => filled($s['weight_to'] ?? null) && filled($s['per_extra_kg'] ?? null))) {
            throw new DomainRuleViolation(__('A price per extra kg belongs to the row without an upper weight.'));
        }

        DB::transaction(function () use ($service, $scope, $slabs) {
            $currency = $this->context->tenantOrFail()->currency;
            $service->newQuery()->whereKey($service->id)->lockForUpdate()->first();
            $query = fn () => BasicRate::query()->where('service_type_id', $service->id)->where('scope', $scope)->where('currency', $currency);
            $describe = fn () => $query()->orderByRaw('weight_to IS NULL')->orderBy('weight_to')->get()->map(fn ($r) => ($r->weight_to ?? '+').': '.$r->amount.($r->per_extra_kg ? " + {$r->per_extra_kg}/kg" : ''))->all();
            $before = $describe();
            $query()->delete();

            foreach ($slabs as $slab) {
                BasicRate::create(['service_type_id' => $service->id, 'scope' => $scope, 'currency' => $currency, 'weight_to' => ($slab['weight_to'] ?? null) ?: null, 'amount' => $slab['amount'], 'per_extra_kg' => filled($slab['per_extra_kg'] ?? null) ? $slab['per_extra_kg'] : null]);
            }

            $this->audit->record('rates.updated', "Changed the {$scope} rates of {$service->name}", $service, ['rates' => $before], ['rates' => $describe()]);
        });
    }

    public function addCategory(string $name): void
    {
        $category = ParcelCategory::create(['name' => $name]);
        $this->audit->record('category.created', "Added the parcel category {$name}", $category);
    }

    public function setCategoryActive(ParcelCategory $category, bool $active): void
    {
        $category->update(['is_active' => $active]);
        $this->audit->recordChanges('category.updated', "Updated the parcel category {$category->name}", $category);
    }

    /** @param  array<string, mixed>  $data */
    public function saveSettings(array $data): void
    {
        $settings = ShippingSettings::current();
        $settings->fill($data)->save();
        $this->audit->recordChanges('operations.updated', 'Changed charges or number formats', $settings);
    }

    /** @return Collection<string, Collection<int, ShipmentStatusRule>> */
    public function steps(): Collection
    {
        return ShipmentStatusRule::query()->get()->toBase()->groupBy('from_status');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{next: array<string, string>, before: list<string>}  $steps  "before" lists the statuses that lead to a new one
     */
    public function saveStatus(ShipmentStatus $status, array $data, array $steps): ShipmentStatus
    {
        return DB::transaction(function () use ($status, $data, $steps) {
            $new = ! $status->exists;

            if ($new) {
                $data['code'] = 'x_'.Str::substr(Str::slug($data['label'], '_') ?: 'status', 0, 28).'_'.Str::lower(Str::random(4));
                $data['sort_order'] = (int) ShipmentStatus::query()->max('sort_order') + 10;
            }

            $status->fill($data)->save();
            $known = ShipmentStatus::query()->get()->keyBy('code');
            $describe = fn () => ShipmentStatusRule::query()->where('from_status', $status->code)->orderBy('to_status')->get()->map(fn ($r) => $r->to_status.($r->same_branch_only ? ' (same branch)' : ''))->all();
            $before = $describe();
            ShipmentStatusRule::query()->where('from_status', $status->code)->delete();

            foreach ($status->category->isClosed() ? [] : $steps['next'] as $to => $how) {
                if ($known->has($to) && $to !== $status->code && $to !== 'booked') {
                    ShipmentStatusRule::create(['from_status' => $status->code, 'to_status' => $to, 'same_branch_only' => $how === 'same']);
                }
            }

            foreach ($new ? $steps['before'] : [] as $from) {
                if ($known->has($from) && ! $known[$from]->category->isClosed()) {
                    ShipmentStatusRule::create(['from_status' => $from, 'to_status' => $status->code]);
                }
            }

            $this->audit->record($new ? 'status.created' : 'status.updated', ($new ? 'Added' : 'Changed')." the shipment status {$status->label}", $status, ['next' => $before], [...$data, 'next' => $describe()]);

            return $status;
        });
    }

    public function deleteStatus(ShipmentStatus $status): void
    {
        if ($status->is_system) {
            throw new DomainRuleViolation(__('Built-in statuses cannot be deleted. Remove the steps that lead to them instead.'));
        }

        DB::transaction(function () use ($status) {
            if (Shipment::query()->where('status', $status->code)->exists() || DB::table('shipment_events')->where('tenant_id', $status->tenant_id)->where('to_status', $status->code)->exists()) {
                throw new DomainRuleViolation(__('This status is part of the history of shipments. Remove the steps that lead to it instead.'));
            }

            $status->delete();
            $this->audit->record('status.deleted', "Deleted the shipment status {$status->label}", $status);
        });
    }
}
