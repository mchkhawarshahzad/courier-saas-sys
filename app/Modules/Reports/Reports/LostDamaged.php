<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;

class LostDamaged extends ShipmentReport
{
    public function key(): string
    {
        return 'lost-damaged';
    }

    public function title(): string
    {
        return 'Lost and damaged';
    }

    public function text(): string
    {
        return 'Shipments recorded as lost or damaged in the period, even if they were found or delivered later.';
    }

    protected function fields(): array
    {
        return ['number', 'booked', 'merchant', 'origin', 'destination', 'status', 'changed', 'remarks', 'cod', 'total'];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $this->having($filters, [StatusCategory::Lost, StatusCategory::Damaged]);
    }

    /**
     * @param  list<StatusCategory>  $categories
     * @return Builder<Shipment>
     */
    private function having(ReportFilters $filters, array $categories): Builder
    {
        return $filters->shipments()->whereHas('events', fn ($q) => $filters->during($q->where('kind', 'status')->whereIn('shipment_events.category', $categories), 'occurred_at'));
    }

    public function summary(ReportFilters $filters): array
    {
        return [
            'Lost or damaged' => $this->count($filters),
            'Lost' => $this->having($filters, [StatusCategory::Lost])->count(),
            'Damaged' => $this->having($filters, [StatusCategory::Damaged])->count(),
            'Declared value' => $this->sum($this->query($filters), 'declared_value'),
        ];
    }
}
