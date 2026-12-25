<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;

class Delivery extends ShipmentReport
{
    public function key(): string
    {
        return 'delivery';
    }

    public function title(): string
    {
        return 'Delivery';
    }

    public function text(): string
    {
        return 'Shipments delivered in the period, whenever they were booked.';
    }

    protected function fields(): array
    {
        return ['number', 'delivered', 'expected', 'on_time', 'attempts', 'merchant', 'service', 'origin', 'destination', 'city', 'cod'];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return $filters->during($filters->shipments(), 'shipments.delivered_at');
    }

    public function summary(ReportFilters $filters): array
    {
        $total = $this->count($filters);
        $onTime = $this->query($filters)->whereColumn('delivered_at', '<=', 'expected_delivery_at')->count();
        $first = $this->query($filters)->whereDoesntHave('events', fn ($q) => $q->where('category', 'failed')->where('kind', 'status'))->count();
        $hours = $this->query($filters)->toBase()->selectRaw('AVG(TIMESTAMPDIFF(MINUTE, created_at, delivered_at)) / 60 AS h')->value('h');

        return [
            'Delivered' => $total, 'On time' => self::percent($onTime, $total), 'Delivered at the first attempt' => self::percent($first, $total),
            'Average time' => $hours === null ? '–' : number_format((float) $hours, 1).' h', 'Cash on delivery' => $this->sum($this->query($filters), 'cod_amount'),
        ];
    }
}
