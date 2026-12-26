<?php

namespace App\Modules\Reports\Reports\Money;

use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class RevenueByService extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'revenue-services';
    }

    public function title(): string
    {
        return 'Revenue by service';
    }

    public function text(): string
    {
        return 'Income without tax in the period, from the ledger, in the currency of the company.';
    }

    public function companyWide(): bool
    {
        return true;
    }

    public function narrows(): array
    {
        return [];
    }

    public function columns(): array
    {
        return ['name' => ['Service'], 'shipments' => ['Shipments', 'number'], 'shipping' => ['Shipping', 'money'], 'returns' => ['Returns', 'money'], 'other' => ['Other', 'money'], 'total' => ['Total', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Shipments' => (int) $rows->sum('shipments'), 'Shipping' => $this->total($rows->pluck('shipping')), 'Returns' => $this->total($rows->pluck('returns')), 'Other' => $this->total($rows->pluck('other')), 'Total' => $this->total($rows->pluck('total'))];
    }

    protected function all(ReportFilters $filters): array
    {
        $names = DB::table('service_types')->where('tenant_id', app(TenantContext::class)->idOrFail())->pluck('name', 'id');
        $rows = $this->within($this->lines()->where('a.type', 'income'), $filters)->groupBy('l.service_type_id')
            ->selectRaw("l.service_type_id as k, SUM(IF(a.purpose = 'shipping_income', l.base_credit - l.base_debit, 0)) as shipping, SUM(IF(a.purpose = 'return_income', l.base_credit - l.base_debit, 0)) as returns, SUM(l.base_credit - l.base_debit) as total, COUNT(DISTINCT IF(a.purpose = 'shipping_income' AND l.credit > 0 AND e.source_type IN ('charge', 'collection'), CONCAT(e.source_type, e.source_id), NULL)) as n")->get();

        return $rows->map(fn ($r) => ['name' => $names[$r->k] ?? __('Not assigned'), 'shipments' => (int) $r->n, 'shipping' => $this->base($r->shipping), 'returns' => $this->base($r->returns), 'other' => $this->base($r->total)->minus($this->base($r->shipping))->minus($this->base($r->returns)), 'total' => $this->base($r->total)])
            ->sortByDesc(fn ($row) => (float) $row['total']->amount())->values()->all();
    }
}
