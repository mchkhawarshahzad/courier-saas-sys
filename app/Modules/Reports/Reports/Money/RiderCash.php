<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;

class RiderCash extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'rider-cash';
    }

    public function title(): string
    {
        return 'Rider cash reconciliation';
    }

    public function text(): string
    {
        return 'What each rider carried before the period, took, handed in and still carries.';
    }

    public function permission(): string
    {
        return 'cash.view';
    }

    public function narrows(): array
    {
        return ['branch', 'rider'];
    }

    public function perRider(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return ['rider' => ['Rider'], 'branch_name' => ['Branch'], 'before' => ['Before', 'money'], 'taken' => ['Taken', 'money'], 'handed' => ['Handed in', 'money'], 'after' => ['At the end', 'money'], 'missing' => ['Missing', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Riders' => $rows->unique('_rider')->count(), 'Taken' => $this->total($rows->pluck('taken')), 'Handed in' => $this->total($rows->pluck('handed')), 'At the end' => $this->total($rows->pluck('after')), 'Missing' => $this->total($rows->pluck('missing'))];
    }

    protected function all(ReportFilters $filters): array
    {
        $riders = $filters->riders()->with('user', 'branch')->get()->keyBy('id');
        $from = $filters->period->from->toDateString();

        return $this->lines(['rider_cash', 'rider_differences'])->where('e.entry_date', '<=', $filters->period->to->toDateString())->whereIn('l.party_id', $riders->keys())->groupBy('l.party_id', 'l.currency')
            ->selectRaw("l.party_id, l.currency, SUM(IF(a.purpose = 'rider_cash' AND e.entry_date < ?, l.debit - l.credit, 0)) as earlier, SUM(IF(a.purpose = 'rider_cash' AND e.entry_date >= ?, l.debit, 0)) as taken, SUM(IF(a.purpose = 'rider_cash' AND e.entry_date >= ?, l.credit, 0)) as handed, SUM(IF(a.purpose = 'rider_cash', l.debit - l.credit, 0)) as later, SUM(IF(a.purpose = 'rider_differences', l.debit - l.credit, 0)) as missing", [$from, $from, $from])->get()
            ->filter(fn ($r) => array_filter([$r->earlier, $r->taken, $r->handed, $r->missing], fn ($v) => bccomp($v, '0', 4) !== 0) !== [])
            ->map(fn ($r) => ['_rider' => $riders[$r->party_id]->ulid, 'rider' => $riders[$r->party_id]->user->name, 'branch_name' => $riders[$r->party_id]->branch->name, 'before' => Money::of($r->earlier, $r->currency), 'taken' => Money::of($r->taken, $r->currency), 'handed' => Money::of($r->handed, $r->currency), 'after' => Money::of($r->later, $r->currency), 'missing' => Money::of($r->missing, $r->currency)])
            ->sortBy('rider')->values()->all();
    }
}
