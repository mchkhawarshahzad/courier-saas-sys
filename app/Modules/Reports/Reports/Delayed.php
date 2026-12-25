<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;

class Delayed extends ShipmentReport
{
    public function key(): string
    {
        return 'delayed';
    }

    public function title(): string
    {
        return 'Delayed';
    }

    public function text(): string
    {
        return 'Every open shipment that is past its expected delivery time now.';
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    protected function fields(): array
    {
        return ['number', 'late', 'expected', 'merchant', 'service', 'origin', 'destination', 'location', 'status', 'changed'];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $filters->shipments()->delayed();
    }

    public function summary(ReportFilters $filters): array
    {
        $late = fn (int $days) => $this->query($filters)->where('expected_delivery_at', '<', now()->subDays($days))->count();

        return ['Delayed' => $this->count($filters), 'More than 1 day' => $late(1), 'More than 3 days' => $late(3), 'More than 7 days' => $late(7)];
    }
}
