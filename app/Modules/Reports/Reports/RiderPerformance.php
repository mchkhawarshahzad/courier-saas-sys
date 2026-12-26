<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\RiderShift;

class RiderPerformance extends ListReport
{
    public function key(): string
    {
        return 'riders';
    }

    public function title(): string
    {
        return 'Rider performance';
    }

    public function text(): string
    {
        return 'What each rider collected, delivered and brought back in the period, and the hours on duty.';
    }

    public function perRider(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return [
            'rider' => ['Rider'], 'branch_name' => ['Branch'], 'delivered' => ['Delivered', 'number'], 'failed' => ['Failed attempts', 'number'], 'success' => ['Success'],
            'picked' => ['Pickups', 'number'], 'returned' => ['Returned to senders', 'number'], 'hours' => ['Hours on duty', 'number'], 'per_hour' => ['Stops per hour', 'number'],
        ];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));
        $done = (int) $rows->sum('delivered');

        return ['Riders' => $rows->count(), 'Delivered' => $done, 'Failed attempts' => (int) $rows->sum('failed'), 'Success' => ShipmentReport::percent($done, $done + (int) $rows->sum('failed')), 'Pickups' => (int) $rows->sum('picked')];
    }

    /** Everyone who works now, and whoever did something in the period. */
    protected function all(ReportFilters $filters): array
    {
        $counts = $filters->attempts()->toBase()->whereNotNull('delivery_attempts.rider_id')
            ->selectRaw("rider_id, SUM(kind = 'delivery' AND outcome <> 'failed') AS delivered, SUM(kind = 'delivery' AND outcome = 'failed') AS failed, SUM(kind = 'pickup' AND outcome <> 'failed') AS picked, SUM(kind = 'return' AND outcome <> 'failed') AS returned, COUNT(*) AS n")
            ->groupBy('rider_id')->get()->keyBy('rider_id');
        // An open shift counts until now.
        $minutes = $filters->during(RiderShift::query(), 'checked_in_at')->toBase()->selectRaw('rider_id, SUM(TIMESTAMPDIFF(MINUTE, checked_in_at, COALESCE(checked_out_at, LEAST(ends_at, ?)))) AS m', [now()])->groupBy('rider_id')->pluck('m', 'rider_id');

        return $filters->riders()->with(['user', 'branch'])->get()->filter(fn (Rider $r) => $r->user->is_active || isset($counts[$r->id]))->map(function (Rider $r) use ($counts, $minutes) {
            $n = $counts->get($r->id);
            $m = max(0, (int) ($minutes[$r->id] ?? 0));

            return [
                '_rider' => $r->ulid, 'rider' => $r->user->name, 'branch_name' => $r->branch->name, 'delivered' => (int) ($n->delivered ?? 0), 'failed' => (int) ($n->failed ?? 0),
                'success' => ShipmentReport::percent((int) ($n->delivered ?? 0), (int) ($n->delivered ?? 0) + (int) ($n->failed ?? 0)), 'picked' => (int) ($n->picked ?? 0), 'returned' => (int) ($n->returned ?? 0),
                'hours' => number_format($m / 60, 1), 'per_hour' => $m >= 30 ? number_format((int) ($n->n ?? 0) / ($m / 60), 1) : null,
            ];
        })->sortByDesc(fn ($row) => $row['delivered'] + $row['picked'])->values()->all();
    }
}
