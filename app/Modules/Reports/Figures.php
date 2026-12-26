<?php

namespace App\Modules\Reports;

use App\Core\Support\LocalTime;
use App\Modules\Branches\BranchAccess;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\ShipmentFilters;
use App\Tenancy\TenantCache;
use Carbon\CarbonImmutable;

/** Counts and series shared by the dashboard and the reports, so both always show the same numbers. */
class Figures
{
    public function __construct(private readonly TenantCache $cache, private readonly BranchAccess $access) {}

    /** @return array{total: int, delayed: int, groups: array<string, int>} shipments booked in the period, by where they stand now */
    public static function standing(ReportFilters $filters): array
    {
        $counts = $filters->booked()->toBase()->selectRaw('category, COUNT(*) AS n, SUM(closed_at IS NULL AND expected_delivery_at < ?) AS late', [now()])
            ->groupBy('category')->get()->keyBy('category');
        $groups = array_map(fn ($group) => (int) array_sum(array_map(fn (StatusCategory $c) => $counts[$c->value]->n ?? 0, $group['categories'])), StatusCategory::groups());

        return ['total' => array_sum($groups), 'delayed' => (int) $counts->sum('late'), 'groups' => $groups];
    }

    /** @return array<string, int> open shipments that need someone to act, at any age */
    public static function alerts(ReportFilters $filters): array
    {
        $counts = [];

        foreach (array_keys(ShipmentFilters::ALERTS) as $alert) {
            $query = $filters->shipments();
            ShipmentFilters::alert($query, $alert);
            $counts[$alert] = $query->count();
        }

        return $counts;
    }

    /**
     * Bookings and deliveries per day, week or month in the company's time zone.
     *
     * @return array{booked: list<array{label: string, value: int}>, delivered: list<array{label: string, value: int}>}
     */
    public static function series(ReportFilters $filters, string $unit): array
    {
        return [
            'booked' => self::perUnit($filters, $unit, 'created_at'),
            'delivered' => self::perUnit($filters, $unit, 'delivered_at'),
        ];
    }

    /** @return list<array{label: string, value: int}> */
    private static function perUnit(ReportFilters $filters, string $unit, string $column): array
    {
        $start = fn (CarbonImmutable $day) => match ($unit) {
            'week' => $day->startOfWeek(), 'month' => $day->startOfMonth(), default => $day->startOfDay(),
        };
        $format = $unit === 'month' ? 'M Y' : 'j M';
        $points = [];

        for ($at = $start($filters->period->from); $at->lessThanOrEqualTo($filters->period->to); $at = $at->add(1, $unit)) {
            $points[$at->toDateString()] = ['label' => $at->format($format), 'value' => 0];
        }

        // Quarter hours fit every time zone's day boundary, also across a clock change.
        $rows = $filters->during($filters->shipments(), "shipments.{$column}")->toBase()
            ->selectRaw("FLOOR(UNIX_TIMESTAMP(shipments.{$column}) / 900) AS slot, COUNT(*) AS n")->groupBy('slot')->get();
        $zone = LocalTime::timezone();

        foreach ($rows as $row) {
            $points[$start(CarbonImmutable::createFromTimestamp((int) $row->slot * 900, $zone))->toDateString()]['value'] += (int) $row->n;
        }

        return array_values($points);
    }

    /**
     * Money figures, straight from the financial reports, so both always agree.
     *
     * @return list<array{label: string, value: string, report: string}>
     */
    public function money(ReportFilters $filters): array
    {
        $reports = ReportCatalogue::for($filters->user);
        $wanted = ['cod-collection' => ['COD' => 'COD collected'], 'cod-outstanding' => ['To be collected' => 'COD to be collected', 'Owed' => 'COD owed to merchants'], 'outstanding' => ['Owed' => 'Merchants owe'], 'profit' => ['Income' => 'Income', 'Expenses' => 'Expenses', 'Profit' => 'Profit', 'Loss' => 'Loss']];
        $wanted = array_intersect_key($wanted, $reports);
        $key = 'money:'.sha1((string) json_encode([$this->access->ids($filters->user), $filters->toArray(), array_keys($wanted)]));

        return $wanted === [] ? [] : $this->cache->remember($key, 60, function () use ($wanted, $reports, $filters) {
            $figures = [];

            foreach ($wanted as $report => $labels) {
                $summary = $reports[$report]->summary($filters);

                foreach (array_intersect_key($labels, $summary) as $from => $label) {
                    $figures[] = ['label' => $label, 'value' => (string) $summary[$from], 'report' => $report];
                }
            }

            return $figures;
        });
    }

    /**
     * Everything on the dashboard, kept for a minute per set of branches.
     *
     * @return array{at: string, standing: array<string, mixed>, alerts: array<string, int>, series: array<string, mixed>, collected: int, riders: list<array<string, mixed>>, branches: list<array<string, mixed>>}
     */
    public function dashboard(ReportFilters $filters, string $unit): array
    {
        $ids = $this->access->ids($filters->user);
        $key = 'dashboard:'.sha1((string) json_encode([$ids, $filters->toArray(), $unit]));

        return $this->cache->remember($key, 60, fn () => [
            'at' => now()->toIso8601String(),
            'standing' => self::standing($filters),
            'alerts' => self::alerts($filters),
            'series' => self::series($filters, $unit),
            'collected' => $filters->attempts()->where('kind', 'pickup')->where('outcome', '!=', 'failed')->whereNotNull('shipment_id')->distinct()->count('shipment_id'),
            'riders' => array_slice(iterator_to_array((new Reports\RiderPerformance)->rows($filters), false), 0, 6),
            'branches' => array_slice(iterator_to_array((new Reports\BranchPerformance)->rows($filters), false), 0, 8),
        ]);
    }
}
