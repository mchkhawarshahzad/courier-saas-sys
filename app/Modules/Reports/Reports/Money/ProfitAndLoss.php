<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;

class ProfitAndLoss extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'profit';
    }

    public function title(): string
    {
        return 'Profit and loss';
    }

    public function text(): string
    {
        return 'Income less expenses in the period, from the ledger, in the currency of the company.';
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
        return ['kind' => ['Kind'], 'code' => ['Code'], 'name' => ['Account'], 'amount' => ['Amount', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));
        $income = $rows->where('_type', 'income')->reduce(fn (Money $sum, $r) => $sum->plus($r['amount']), $this->base());
        $expenses = $rows->where('_type', 'expense')->reduce(fn (Money $sum, $r) => $sum->plus($r['amount']), $this->base());
        $profit = $income->minus($expenses);
        $margin = $income->isZero() || $income->isNegative() ? '–' : bcdiv(bcmul($profit->amount(), '100', 4), $income->amount(), 1).'%';

        return ['Income' => $income->format(), 'Expenses' => $expenses->format(), $profit->isNegative() ? 'Loss' : 'Profit' => $profit->format(), 'Margin' => $margin];
    }

    protected function all(ReportFilters $filters): array
    {
        return $this->within($this->lines()->whereIn('a.type', ['income', 'expense']), $filters)->when($filters->branchId !== null, fn ($q) => $q->where('l.branch_id', $filters->branchId))
            ->groupBy('a.id', 'a.type', 'a.code', 'a.name')->orderByRaw("a.type = 'expense'")->orderBy('a.code')->selectRaw('a.type, a.code, a.name, SUM(l.base_credit - l.base_debit) as amount')->get()
            ->map(fn ($r) => ['_type' => $r->type, 'kind' => __($r->type === 'income' ? 'Income' : 'Expenses'), 'code' => $r->code, 'name' => $r->name, 'amount' => $r->type === 'income' ? $this->base($r->amount) : $this->base()->minus($this->base($r->amount))])->all();
    }
}
