<?php

namespace App\Modules\Reports\Reports\Money;

use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;

class TrialBalance extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'trial-balance';
    }

    public function title(): string
    {
        return 'Trial balance';
    }

    public function text(): string
    {
        return 'The balance of every account at the end of the period, in the currency of the company.';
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
        return ['code' => ['Code'], 'name' => ['Account'], 'kind' => ['Kind'], 'debit' => ['Debit', 'money'], 'credit' => ['Credit', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Accounts' => $rows->count(), 'Debit' => $this->total($rows->pluck('debit')), 'Credit' => $this->total($rows->pluck('credit'))];
    }

    protected function all(ReportFilters $filters): array
    {
        return $this->lines()->where('e.entry_date', '<=', $filters->period->to->toDateString())->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')
            ->selectRaw('a.code, a.name, a.type, SUM(l.base_debit - l.base_credit) as amount')->get()
            ->map(function ($r) {
                $m = $this->base($r->amount);

                return ['code' => $r->code, 'name' => $r->name, 'kind' => __(LedgerAccount::TYPES[$r->type]), 'debit' => $m->isNegative() ? $this->base() : $m, 'credit' => $m->isNegative() ? $this->base()->minus($m) : $this->base()];
            })->all();
    }
}
