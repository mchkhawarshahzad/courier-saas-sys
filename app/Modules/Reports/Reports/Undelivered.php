<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use App\Modules\Shipments\Enums\StatusCategory;
use Illuminate\Database\Eloquent\Builder;

class Undelivered extends ShipmentReport
{
    public function key(): string
    {
        return 'undelivered';
    }

    public function title(): string
    {
        return 'Undelivered';
    }

    public function text(): string
    {
        return 'Shipments booked in the period that are not delivered: failed, on hold, returning, damaged, lost or returned.';
    }

    protected function fields(): array
    {
        return ['number', 'booked', 'merchant', 'origin', 'destination', 'city', 'status', 'changed', 'attempts', 'remarks', 'cod'];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $filters->booked()->whereIn('category', self::categories());
    }

    /** @return list<StatusCategory> */
    private static function categories(): array
    {
        return [StatusCategory::Failed, StatusCategory::Held, StatusCategory::Damaged, StatusCategory::Returning, StatusCategory::Returned, StatusCategory::Lost];
    }

    public function summary(ReportFilters $filters): array
    {
        $counts = $this->query($filters)->toBase()->selectRaw('category, COUNT(*) AS n')->groupBy('category')->pluck('n', 'category');
        $summary = ['Undelivered' => (int) $counts->sum()];

        foreach (self::categories() as $category) {
            $summary[$category->label()] = (int) ($counts[$category->value] ?? 0);
        }

        return $summary;
    }
}
