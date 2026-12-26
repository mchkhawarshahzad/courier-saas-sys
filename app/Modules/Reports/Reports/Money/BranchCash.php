<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;

class BranchCash extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'branch-cash';
    }

    public function title(): string
    {
        return 'Branch cash reconciliation';
    }

    public function text(): string
    {
        return 'What the till of each branch held before the period, received, gave out and holds at the end.';
    }

    public function permission(): string
    {
        return 'cash.view';
    }

    public function narrows(): array
    {
        return ['branch'];
    }

    public function columns(): array
    {
        return ['branch' => ['Branch'], 'before' => ['Before', 'money'], 'in' => ['In', 'money'], 'out' => ['Out', 'money'], 'after' => ['At the end', 'money'], 'waiting' => ['To be counted', 'money'], 'moving' => ['On the way', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Branches' => $rows->unique('_branch')->count(), 'In' => $this->total($rows->pluck('in')), 'Out' => $this->total($rows->pluck('out')), 'At the end' => $this->total($rows->pluck('after')), 'On the way' => $this->total($rows->pluck('moving'))];
    }

    protected function all(ReportFilters $filters): array
    {
        $branches = $filters->branches()->orderBy('name')->get()->keyBy('id');
        $from = $filters->period->from->toDateString();

        return $this->lines(['branch_cash', 'awaiting_count', 'cash_in_transit'])->where('e.entry_date', '<=', $filters->period->to->toDateString())->whereIn('l.party_id', $branches->keys())->groupBy('l.party_id', 'l.currency')
            ->selectRaw("l.party_id, l.currency, SUM(IF(a.purpose = 'branch_cash' AND e.entry_date < ?, l.debit - l.credit, 0)) as earlier, SUM(IF(a.purpose = 'branch_cash' AND e.entry_date >= ?, l.debit, 0)) as received, SUM(IF(a.purpose = 'branch_cash' AND e.entry_date >= ?, l.credit, 0)) as given, SUM(IF(a.purpose = 'branch_cash', l.debit - l.credit, 0)) as later, SUM(IF(a.purpose = 'awaiting_count', l.debit - l.credit, 0)) as waiting, SUM(IF(a.purpose = 'cash_in_transit', l.debit - l.credit, 0)) as moving", [$from, $from, $from])->get()
            ->map(fn ($r) => ['_branch' => $branches[$r->party_id]->ulid, 'branch' => $branches[$r->party_id]->title(), 'before' => Money::of($r->earlier, $r->currency), 'in' => Money::of($r->received, $r->currency), 'out' => Money::of($r->given, $r->currency), 'after' => Money::of($r->later, $r->currency), 'waiting' => Money::of($r->waiting, $r->currency), 'moving' => Money::of($r->moving, $r->currency)])
            ->sortBy('branch')->values()->all();
    }
}
