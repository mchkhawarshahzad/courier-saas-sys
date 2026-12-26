<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Branches\Models\Branch;
use App\Modules\Reports\ReportFilters;
use Illuminate\Support\Collection;

class BranchPerformance extends Report
{
    public function key(): string
    {
        return 'branches';
    }

    public function title(): string
    {
        return 'Branch performance';
    }

    public function text(): string
    {
        return 'What each branch booked and delivered in the period, and what it holds now. Deliveries count for the destination branch.';
    }

    public function columns(): array
    {
        return [
            'branch' => ['Branch'], 'booked' => ['Booked', 'number'], 'delivered' => ['Delivered', 'number'], 'on_time' => ['On time'], 'failed' => ['Failed attempts', 'number'],
            'returned' => ['Returned', 'number'], 'stock' => ['In stock now', 'number'], 'delayed' => ['Delayed now', 'number'],
        ];
    }

    public function rows(ReportFilters $filters): iterable
    {
        return $this->all($filters);
    }

    public function count(ReportFilters $filters): int
    {
        return $this->branches($filters)->count();
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        return array_slice($this->all($filters), ($page - 1) * $size, $size);
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Branches' => $rows->count(), 'Booked' => (int) $rows->sum('booked'), 'Delivered' => (int) $rows->sum('delivered'), 'Failed attempts' => (int) $rows->sum('failed'), 'In stock now' => (int) $rows->sum('stock')];
    }

    /** @return Collection<int, Branch> */
    private function branches(ReportFilters $filters): Collection
    {
        return Branch::query()->visibleTo($filters->user)->when($filters->values['branch'] ?? null, fn ($q, $v) => $q->where('ulid', $v))->orderBy('name')->get()->toBase();
    }

    /** @return list<array<string, mixed>> busiest first */
    private function all(ReportFilters $filters): array
    {
        $per = fn ($query, string $column, string $select = 'COUNT(*)') => $query->toBase()->selectRaw("{$column} AS b, {$select} AS n")->groupBy('b')->pluck('n', 'b');
        $delivered = fn () => $filters->during($filters->shipments(), 'shipments.delivered_at');
        $booked = $per($filters->booked(), 'origin_branch_id');
        $done = $per($delivered(), 'destination_branch_id');
        $punctual = $per($delivered()->whereColumn('delivered_at', '<=', 'expected_delivery_at'), 'destination_branch_id');
        $failed = $per($filters->during($filters->shipments()->join('shipment_events as e', fn ($j) => $j->on('e.shipment_id', '=', 'shipments.id')->on('e.tenant_id', '=', 'shipments.tenant_id'))->where('e.category', 'failed')->where('e.kind', 'status'), 'e.occurred_at'), 'destination_branch_id');
        $returned = $per($filters->during($filters->shipments()->where('category', 'returned'), 'shipments.closed_at'), 'origin_branch_id');
        $stock = $per($filters->shipments()->whereNull('closed_at'), 'current_branch_id');
        $delayed = $per($filters->shipments()->delayed(), 'destination_branch_id');
        $n = fn (Collection $counts, int $id) => (int) ($counts[$id] ?? 0);

        return $this->branches($filters)->map(fn (Branch $b) => [
            '_branch' => $b->ulid, 'branch' => $b->title(), 'booked' => $n($booked, $b->id), 'delivered' => $n($done, $b->id),
            'on_time' => ShipmentReport::percent($n($punctual, $b->id), $n($done, $b->id)), 'failed' => $n($failed, $b->id), 'returned' => $n($returned, $b->id),
            'stock' => $n($stock, $b->id), 'delayed' => $n($delayed, $b->id),
        ])->sortByDesc(fn ($row) => $row['booked'] + $row['delivered'])->values()->all();
    }
}
