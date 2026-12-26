<?php

namespace App\Modules\Reports\Reports\Money;

use App\Core\Money\Money;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\Report;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One row per record. Read in portions, so it may be long. */
abstract class RecordReport extends Report
{
    use Totals;

    /** @return Builder<covariant Model> */
    abstract protected function query(ReportFilters $filters): Builder;

    /** @return array<string, mixed> */
    abstract protected function row(Model $record): array;

    public function rows(ReportFilters $filters): iterable
    {
        foreach ($this->query($filters)->lazyById(500) as $record) {
            yield $this->row($record);
        }
    }

    public function count(ReportFilters $filters): int
    {
        return $this->query($filters)->count();
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        return array_values($this->query($filters)->orderBy('id')->forPage($page, $size)->get()->map(fn (Model $m) => $this->row($m))->all());
    }

    /** Sums of a column, one per currency. */
    protected function sum(ReportFilters $filters, string $expression): string
    {
        return $this->total($this->query($filters)->toBase()->groupBy('currency')->selectRaw("currency, SUM({$expression}) as n")->get()->map(fn ($r) => Money::of($r->n, $r->currency)));
    }
}
