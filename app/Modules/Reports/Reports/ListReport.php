<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;

/** A report with one row per branch, rider or place: short enough to count at once. */
abstract class ListReport extends Report
{
    /** @return list<array<string, mixed>> */
    abstract protected function all(ReportFilters $filters): array;

    public function rows(ReportFilters $filters): iterable
    {
        return $this->all($filters);
    }

    public function count(ReportFilters $filters): int
    {
        return count($this->all($filters));
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        return array_slice($this->all($filters), ($page - 1) * $size, $size);
    }
}
