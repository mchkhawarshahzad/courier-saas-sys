<?php

namespace App\Modules\Reports\Reports;

use App\Core\Money\Money;
use App\Modules\Partners\Models\CommissionEntry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\Money\Totals;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FranchisePerformance extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'franchises';
    }

    public function title(): string
    {
        return 'Franchise performance';
    }

    public function text(): string
    {
        return 'What the branches of each franchise booked and delivered, what the delivered shipments they booked brought in without tax, and the commission they earned.';
    }

    public function permission(): ?string
    {
        return 'partners.view';
    }

    public function advanced(): bool
    {
        return true;
    }

    public function narrows(): array
    {
        return ['branch'];
    }

    public function columns(): array
    {
        return [
            'franchise' => ['Franchise'], 'branches' => ['Branches', 'number'], 'booked' => ['Booked', 'number'], 'delivered' => ['Delivered', 'number'], 'on_time' => ['On time'], 'failed' => ['Failed attempts', 'number'],
            'revenue' => ['Revenue', 'money'], 'commission' => ['Commission', 'money'],
        ];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Franchises' => $rows->count(), 'Booked' => (int) $rows->sum('booked'), 'Delivered' => (int) $rows->sum('delivered'), 'Revenue' => $this->total(array_merge(...$rows->pluck('_revenue')->all())), 'Commission' => $this->total(array_merge(...$rows->pluck('_commission')->all()))];
    }

    protected function all(ReportFilters $filters): array
    {
        $partners = Partner::query()->visibleTo($filters->user)->where('kind', 'franchise')->with('branches')->when($filters->branchId, fn ($q, $id) => $q->whereHas('branches', fn ($b) => $b->whereKey($id)))->orderBy('name')->get();

        return $partners->map(fn (Partner $p) => $this->of($p, $filters))->sortByDesc(fn ($row) => $row['booked'] + $row['delivered'])->values()->all();
    }

    /** @return array<string, mixed> the same figures for the page of one franchise */
    public function of(Partner $partner, ReportFilters $filters): array
    {
        $ids = $partner->branches->modelKeys();
        $delivered = fn () => $filters->during(Shipment::query()->where('category', 'delivered'), 'shipments.delivered_at');
        $here = fn () => $delivered()->whereIn('destination_branch_id', $ids);
        $money = fn (Collection $rows) => $rows->map(fn ($r) => Money::of($r->v, $r->currency))->all();
        $revenue = $money($delivered()->whereIn('origin_branch_id', $ids)->join('shipment_charges as c', 'c.shipment_id', '=', 'shipments.id')->where('c.kind', '!=', 'tax')->toBase()->groupBy('shipments.currency')->selectRaw('shipments.currency, SUM(c.amount) as v')->get());
        $commission = $money(CommissionEntry::query()->where('partner_id', $partner->id)->whereBetween('earned_on', [$filters->period->from->toDateString(), $filters->period->to->toDateString()])->toBase()->groupBy('currency')->selectRaw('currency, SUM(amount) as v')->get());
        $done = $here()->count();

        return [
            '_partner' => $partner->ulid, '_revenue' => $revenue, '_commission' => $commission, 'franchise' => "{$partner->code} {$partner->name}", 'branches' => count($ids),
            'booked' => $filters->during(Shipment::query()->whereIn('origin_branch_id', $ids), 'shipments.created_at')->count(), 'delivered' => $done,
            'on_time' => ShipmentReport::percent($here()->whereColumn('delivered_at', '<=', 'expected_delivery_at')->count(), $done),
            'failed' => $filters->during(DB::table('shipment_events as e')->join('shipments as s', 's.id', '=', 'e.shipment_id')->where('e.tenant_id', $partner->tenant_id)->whereIn('s.destination_branch_id', $ids)->where('e.category', 'failed')->where('e.kind', 'status'), 'e.occurred_at')->count(),
            'revenue' => $this->total($revenue), 'commission' => $this->total($commission),
        ];
    }
}
