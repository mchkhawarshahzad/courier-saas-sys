<?php

namespace App\Modules\Reports\Reports\Money;

use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;

class Expenses extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'expenses';
    }

    public function title(): string
    {
        return 'Expenses';
    }

    public function text(): string
    {
        return 'What each kind of expense cost in the period, without tax you get back, from the ledger.';
    }

    public function companyWide(): bool
    {
        return true;
    }

    public function narrows(): array
    {
        return ['branch'];
    }

    public function columns(): array
    {
        return ['code' => ['Code'], 'name' => ['Kind'], 'entries' => ['Entries', 'number'], 'amount' => ['Amount', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Entries' => (int) $rows->sum('entries'), 'Total' => $this->total($rows->pluck('amount'))];
    }

    protected function all(ReportFilters $filters): array
    {
        return $this->within($this->lines()->where('a.type', 'expense'), $filters)->when($filters->branchId !== null, fn ($q) => $q->where('l.branch_id', $filters->branchId))
            ->groupBy('a.id', 'a.code', 'a.name')->orderBy('a.code')->selectRaw('a.code, a.name, COUNT(DISTINCT e.id) as n, SUM(l.base_debit - l.base_credit) as amount')->get()
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'entries' => (int) $r->n, 'amount' => $this->base($r->amount)])->all();
    }
}
