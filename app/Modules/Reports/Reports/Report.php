<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;

abstract class Report
{
    abstract public function key(): string;

    abstract public function title(): string;

    /** Which shipments are in it, in one sentence. */
    abstract public function text(): string;

    /** @return array<string, array{0: string, 1?: string}> key => [heading, type: text, number, money, percent, time or date] */
    abstract public function columns(): array;

    /** @return iterable<int, array<string, mixed>> every row, read in small portions */
    abstract public function rows(ReportFilters $filters): iterable;

    /** @return array<string, int|string> headline figures */
    abstract public function summary(ReportFilters $filters): array;

    abstract public function count(ReportFilters $filters): int;

    /** @return list<array<string, mixed>> one page of rows for the screen */
    abstract public function page(ReportFilters $filters, int $page, int $size): array;

    /** True when it can be narrowed to one rider. */
    public function perRider(): bool
    {
        return false;
    }

    /** True when the plan must include advanced reports. */
    public function advanced(): bool
    {
        return false;
    }

    /** Needed besides access to reports. */
    public function permission(): ?string
    {
        return null;
    }

    /** True when it cannot be split by branch, so only people who see every branch get it. */
    public function companyWide(): bool
    {
        return false;
    }

    /** @return list<string> what it can be narrowed to: branch, service, merchant, rider */
    public function narrows(): array
    {
        return ['branch', 'service', 'merchant', ...($this->perRider() ? ['rider'] : [])];
    }

    /** False when the report looks at the present and the period has no meaning. */
    public function usesPeriod(): bool
    {
        return true;
    }
}
