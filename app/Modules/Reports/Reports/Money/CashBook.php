<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\Report;
use Illuminate\Database\Query\Builder;
use stdClass;

class CashBook extends Report
{
    use Totals;

    public function key(): string
    {
        return 'cash-book';
    }

    public function title(): string
    {
        return 'Cash book';
    }

    public function text(): string
    {
        return 'Every movement of the tills and bank accounts in the period, in the order it was posted.';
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
        return ['date' => ['Date', 'date'], 'entry' => ['Entry'], 'text' => ['Text'], 'place' => ['Till or bank'], 'in' => ['In', 'money'], 'out' => ['Out', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $sums = $this->movements($filters)->groupBy('l.currency')->selectRaw('l.currency, SUM(l.debit) as i, SUM(l.credit) as o')->get();

        return ['Movements' => $this->count($filters), 'In' => $this->total($sums->map(fn ($r) => Money::of($r->i, $r->currency))), 'Out' => $this->total($sums->map(fn ($r) => Money::of($r->o, $r->currency)))];
    }

    public function count(ReportFilters $filters): int
    {
        return $this->movements($filters)->count();
    }

    public function rows(ReportFilters $filters): iterable
    {
        $names = $this->names();

        foreach ($this->select($filters)->lazyById(500, 'l.id', 'id') as $line) {
            yield $this->row($line, $names);
        }
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        $names = $this->names();

        return array_values($this->select($filters)->orderBy('l.id')->forPage($page, $size)->get()->map(fn ($l) => $this->row($l, $names))->all());
    }

    private function movements(ReportFilters $filters): Builder
    {
        return $this->within($this->lines(['branch_cash', 'bank']), $filters)->when($filters->branchId !== null, fn ($q) => $q->where('l.party_type', 'branch')->where('l.party_id', $filters->branchId));
    }

    private function select(ReportFilters $filters): Builder
    {
        return $this->movements($filters)->select('l.id', 'l.debit', 'l.credit', 'l.currency', 'l.party_type', 'l.party_id', 'e.entry_date', 'e.number', 'e.description');
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return [...Branch::query()->get()->mapWithKeys(fn (Branch $b) => ["branch.{$b->id}" => $b->title()])->all(), ...BankAccount::query()->get()->mapWithKeys(fn (BankAccount $b) => ["bank.{$b->id}" => $b->name])->all()];
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function row(stdClass $l, array $names): array
    {
        return ['date' => $l->entry_date, 'entry' => (string) $l->number, 'text' => $l->description, 'place' => $names["{$l->party_type}.{$l->party_id}"] ?? '', 'in' => Money::of($l->debit, $l->currency), 'out' => Money::of($l->credit, $l->currency)];
    }
}
