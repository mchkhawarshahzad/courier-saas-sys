<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;

class Ageing extends ShipmentReport
{
    public const BUCKETS = ['0–1 days' => [0, 2], '2–3 days' => [2, 4], '4–7 days' => [4, 8], '8–14 days' => [8, 15], '15 days or more' => [15, null]];

    public function key(): string
    {
        return 'ageing';
    }

    public function title(): string
    {
        return 'Ageing';
    }

    public function text(): string
    {
        return 'Every shipment that is still open now, by days since booking.';
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    protected function fields(): array
    {
        return ['number', 'age', 'booked', 'merchant', 'origin', 'destination', 'location', 'status', 'changed', 'expected'];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $filters->shipments()->whereNull('closed_at');
    }

    public function summary(ReportFilters $filters): array
    {
        $summary = ['Open' => $this->count($filters)];

        foreach (self::BUCKETS as $label => [$from, $until]) {
            $summary[$label] = $this->query($filters)->where('shipments.created_at', '<=', now()->subDays($from))
                ->when($until !== null, fn ($q) => $q->where('shipments.created_at', '>', now()->subDays((int) $until)))->count();
        }

        return $summary;
    }
}
