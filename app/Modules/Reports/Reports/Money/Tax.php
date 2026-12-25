<?php

namespace App\Modules\Reports\Reports\Money;

use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;
use Carbon\CarbonImmutable;

class Tax extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'tax';
    }

    public function title(): string
    {
        return 'Tax';
    }

    public function text(): string
    {
        return 'Tax charged to customers and tax paid on expenses, for each month in the period, from the ledger.';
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
        return ['month' => ['Month'], 'charged' => ['Charged', 'money'], 'paid' => ['Paid on expenses', 'money'], 'owed' => ['Owed', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Charged' => $this->total($rows->pluck('charged')), 'Paid on expenses' => $this->total($rows->pluck('paid')), 'Owed' => $this->total($rows->pluck('owed'))];
    }

    /** Reversals count where the tax they take back was counted. */
    protected function all(ReportFilters $filters): array
    {
        return $this->within($this->lines(['tax_payable']), $filters)->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversal_of_id')->groupByRaw("DATE_FORMAT(e.entry_date, '%Y-%m')")->orderBy('month')
            ->selectRaw("DATE_FORMAT(e.entry_date, '%Y-%m') as month, SUM(IF(COALESCE(o.source_type, e.source_type) = 'expense', l.base_debit - l.base_credit, 0)) as paid, SUM(l.base_credit - l.base_debit) as owed")->get()
            ->map(fn ($r) => ['month' => CarbonImmutable::parse($r->month.'-01')->isoFormat('MMMM YYYY'), 'charged' => $this->base($r->owed)->plus($this->base($r->paid)), 'paid' => $this->base($r->paid), 'owed' => $this->base($r->owed)])->all();
    }
}
