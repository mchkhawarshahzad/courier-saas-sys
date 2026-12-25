<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Reports\ReportFilters;

/** Merchants may see it for their own shipments, like the shipment reports. */
class DeliverySuccess extends ListReport
{
    public function key(): string
    {
        return 'success';
    }

    public function title(): string
    {
        return 'Delivery success';
    }

    public function text(): string
    {
        return 'Every delivery tried in the period by destination city, with the reasons why it did not work.';
    }

    public function perRider(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return [
            'city' => ['City'], 'tried' => ['Attempts', 'number'], 'delivered' => ['Delivered', 'number'], 'first' => ['At the first attempt', 'number'], 'success' => ['Success'],
            'failed' => ['Failed attempts', 'number'], 'reason' => ['Most frequent reason'],
        ];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));
        $tried = (int) $rows->sum('tried');
        $done = (int) $rows->sum('delivered');

        return ['Attempts' => $tried, 'Delivered' => $done, 'Success' => ShipmentReport::percent($done, $tried), 'Delivered at the first attempt' => ShipmentReport::percent((int) $rows->sum('first'), $done)];
    }

    protected function all(ReportFilters $filters): array
    {
        $attempts = fn () => $filters->attempts()->toBase()->join('shipments as s', 's.id', '=', 'delivery_attempts.shipment_id')->where('delivery_attempts.kind', 'delivery');
        $reasons = [];

        foreach ($attempts()->where('outcome', 'failed')->selectRaw('s.receiver_city AS city, reason, COUNT(*) AS n')->groupBy('city', 'reason')->orderBy('n')->get() as $row) {
            $reasons[mb_strtolower($row->city)] = DeliveryAttempt::REASONS['delivery'][$row->reason][0] ?? $row->reason; // the last one is the most frequent
        }

        return $attempts()->selectRaw("s.receiver_city AS city, COUNT(*) AS tried, SUM(outcome <> 'failed') AS delivered, SUM(outcome <> 'failed' AND NOT EXISTS (SELECT 1 FROM delivery_attempts a WHERE a.shipment_id = delivery_attempts.shipment_id AND a.kind = 'delivery' AND a.outcome = 'failed' AND a.id < delivery_attempts.id)) AS first")
            ->groupBy('city')->orderByDesc('tried')->orderBy('city')->get()->map(fn ($row) => [
                'city' => $row->city, 'tried' => (int) $row->tried, 'delivered' => (int) $row->delivered, 'first' => (int) $row->first, 'success' => ShipmentReport::percent((int) $row->delivered, (int) $row->tried),
                'failed' => (int) $row->tried - (int) $row->delivered, 'reason' => isset($reasons[mb_strtolower($row->city)]) ? __($reasons[mb_strtolower($row->city)]) : null,
            ])->all();
    }
}
