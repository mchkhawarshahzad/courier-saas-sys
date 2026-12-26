<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\Figures;
use App\Modules\Reports\ReportFilters;
use App\Modules\Shipments\Enums\StatusCategory;
use Illuminate\Database\Eloquent\Builder;

class Booking extends ShipmentReport
{
    public function key(): string
    {
        return 'booking';
    }

    public function title(): string
    {
        return 'Booking';
    }

    public function text(): string
    {
        return 'Shipments booked in the period, with their status today.';
    }

    protected function fields(): array
    {
        return ['number', 'booked', 'reference', 'merchant', 'service', 'origin', 'destination', 'city', 'pieces', 'weight', 'cod', 'total', 'status'];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $filters->booked();
    }

    public function summary(ReportFilters $filters): array
    {
        $standing = Figures::standing($filters);
        $summary = ['Booked' => $standing['total'], 'Charges' => $this->sum($filters->booked(), 'total_amount'), 'Cash on delivery' => $this->sum($filters->booked(), 'cod_amount')];

        foreach (StatusCategory::groups() as $key => $group) {
            $summary[$group['label']] = $standing['groups'][$key];
        }

        return $summary;
    }
}
