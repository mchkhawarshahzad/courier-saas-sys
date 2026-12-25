<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Core\Support\LocalTime;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\ListReport;

class Outstanding extends ListReport
{
    use Totals;

    public function key(): string
    {
        return 'outstanding';
    }

    public function title(): string
    {
        return 'Customer outstanding';
    }

    public function text(): string
    {
        return 'What merchants owe now, by how late their invoices are, with charges that have no invoice yet and credit they hold.';
    }

    public function permission(): string
    {
        return 'invoices.view';
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    public function narrows(): array
    {
        return ['merchant'];
    }

    public function columns(): array
    {
        return ['merchant' => ['Merchant'], 'current' => ['Not due', 'money'], 'd30' => ['1–30 days late', 'money'], 'd60' => ['31–60 days late', 'money'], 'more' => ['Over 60 days late', 'money'], 'invoiced' => ['Invoiced', 'money'], 'uninvoiced' => ['Not invoiced', 'money'], 'credit' => ['Credit', 'money'], 'total' => ['Owed', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Merchants' => $rows->unique('_merchant')->count(), 'Invoiced' => $this->total($rows->pluck('invoiced')), 'Not invoiced' => $this->total($rows->pluck('uninvoiced')), 'Credit' => $this->total($rows->pluck('credit')), 'Owed' => $this->total($rows->pluck('total'))];
    }

    protected function all(ReportFilters $filters): array
    {
        $merchants = $filters->merchants()->get()->keyBy('id');
        $today = now(LocalTime::timezone())->toDateString();
        $late = Invoice::query()->toBase()->whereIn('merchant_id', $merchants->keys())->where('kind', '!=', 'credit_note')->whereColumn('settled', '<', 'total')->groupBy('merchant_id', 'currency')
            ->selectRaw('merchant_id, currency, SUM(IF(DATEDIFF(?, due_on) BETWEEN 1 AND 30, total - settled, 0)) as d30, SUM(IF(DATEDIFF(?, due_on) BETWEEN 31 AND 60, total - settled, 0)) as d60, SUM(IF(DATEDIFF(?, due_on) > 60, total - settled, 0)) as more', [$today, $today, $today])->get()->keyBy(fn ($r) => "{$r->merchant_id}.{$r->currency}");

        return $this->lines(['receivables', 'uninvoiced', 'merchant_credit'])->whereIn('l.party_id', $merchants->keys())->groupBy('l.party_id', 'l.currency')
            ->selectRaw("l.party_id, l.currency, SUM(IF(a.purpose = 'receivables', l.debit - l.credit, 0)) as invoiced, SUM(IF(a.purpose = 'uninvoiced', l.debit - l.credit, 0)) as uninvoiced, SUM(IF(a.purpose = 'merchant_credit', l.credit - l.debit, 0)) as credit")->havingRaw('invoiced <> 0 OR uninvoiced <> 0 OR credit <> 0')->get()
            ->map(function ($r) use ($merchants, $late) {
                $m = fn ($v) => Money::of((string) ($v ?? '0'), $r->currency);
                $l = $late->get("{$r->party_id}.{$r->currency}");
                [$d30, $d60, $more] = [$m($l?->d30), $m($l?->d60), $m($l?->more)];

                return ['_merchant' => $merchants[$r->party_id]->ulid, 'merchant' => $merchants[$r->party_id]->business_name, 'current' => $m($r->invoiced)->minus($d30)->minus($d60)->minus($more), 'd30' => $d30, 'd60' => $d60, 'more' => $more, 'invoiced' => $m($r->invoiced), 'uninvoiced' => $m($r->uninvoiced), 'credit' => $m($r->credit), 'total' => $m($r->invoiced)->plus($m($r->uninvoiced))->minus($m($r->credit))];
            })->sortBy('merchant')->values()->all();
    }
}
