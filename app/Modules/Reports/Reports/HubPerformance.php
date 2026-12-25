<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Branches\Models\Branch;
use App\Modules\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

class HubPerformance extends ListReport
{
    public function key(): string
    {
        return 'hubs';
    }

    public function title(): string
    {
        return 'Hub performance';
    }

    public function text(): string
    {
        return 'Pieces that came in and went out of each branch in the period, how long they stayed, and what was missing or damaged on manifests that arrived.';
    }

    public function columns(): array
    {
        return [
            'branch' => ['Branch'], 'in' => ['Pieces in', 'number'], 'out' => ['Pieces out', 'number'], 'stay' => ['Average stay (h)', 'number'], 'sent' => ['Manifests sent', 'number'], 'arrived' => ['Manifests received', 'number'],
            'missing' => ['Missing', 'number'], 'damaged' => ['Damaged', 'number'], 'extra' => ['Extra', 'number'], 'stock' => ['Pieces in stock now', 'number'],
        ];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Pieces in' => (int) $rows->sum('in'), 'Pieces out' => (int) $rows->sum('out'), 'Manifests received' => (int) $rows->sum('arrived'), 'Missing' => (int) $rows->sum('missing'), 'Damaged' => (int) $rows->sum('damaged')];
    }

    protected function all(ReportFilters $filters): array
    {
        $shipments = $filters->shipments()->toBase()->select('shipments.id');
        // Handing a piece to a run or trip and back is one way out and one way in; a change inside the branch is neither.
        $moves = fn () => $filters->during(DB::table('custody_events')->where('custody_events.tenant_id', $filters->user->tenant_id)->whereIn('custody_events.shipment_id', $shipments), 'custody_events.occurred_at');
        $in = $moves()->where('to_type', 'branch')->where('cause', '!=', 'correction')->whereRaw("NOT (from_type <=> 'branch' AND from_id <=> to_id)")->selectRaw('to_id AS b, COUNT(*) AS n')->groupBy('b')->pluck('n', 'b');
        $out = $moves()->where('from_type', 'branch')->where('cause', '!=', 'correction')->whereRaw("NOT (to_type <=> 'branch' AND from_id <=> to_id)")
            ->selectRaw("from_id AS b, COUNT(*) AS n, AVG(TIMESTAMPDIFF(MINUTE, (SELECT MAX(p.occurred_at) FROM custody_events p WHERE p.piece_id = custody_events.piece_id AND p.id < custody_events.id AND p.to_type = 'branch' AND p.to_id = custody_events.from_id), occurred_at)) AS m")
            ->groupBy('b')->get()->keyBy('b');
        $manifests = fn (string $column) => $filters->during(DB::table('manifests')->where('tenant_id', $filters->user->tenant_id), $column);
        $sent = $manifests('dispatched_at')->selectRaw('from_branch_id AS b, COUNT(*) AS n')->groupBy('b')->pluck('n', 'b');
        $arrived = $manifests('received_at')->selectRaw('to_branch_id AS b, COUNT(*) AS n')->groupBy('b')->pluck('n', 'b');
        $wrong = $filters->during(DB::table('manifest_items as i')->join('manifests as m', 'm.id', '=', 'i.manifest_id')->where('m.tenant_id', $filters->user->tenant_id), 'm.received_at')
            ->selectRaw("m.to_branch_id AS b, SUM(i.result = 'missing') AS missing, SUM(i.result = 'damaged') AS damaged, SUM(i.result = 'extra') AS extra")->groupBy('b')->get()->keyBy('b');
        $stock = DB::table('shipment_pieces')->where('tenant_id', $filters->user->tenant_id)->where('holder_type', 'branch')->whereIn('shipment_id', $filters->shipments()->toBase()->whereNull('closed_at')->select('shipments.id'))->selectRaw('holder_id AS b, COUNT(*) AS n')->groupBy('b')->pluck('n', 'b');

        return Branch::query()->visibleTo($filters->user)->when($filters->values['branch'] ?? null, fn ($q, $v) => $q->where('ulid', $v))->orderBy('name')->get()->map(fn (Branch $b) => [
            '_branch' => $b->ulid, 'branch' => $b->title(), 'in' => (int) ($in[$b->id] ?? 0), 'out' => (int) ($out[$b->id]->n ?? 0),
            'stay' => isset($out[$b->id]->m) ? number_format((float) $out[$b->id]->m / 60, 1) : null, 'sent' => (int) ($sent[$b->id] ?? 0), 'arrived' => (int) ($arrived[$b->id] ?? 0),
            'missing' => (int) ($wrong[$b->id]->missing ?? 0), 'damaged' => (int) ($wrong[$b->id]->damaged ?? 0), 'extra' => (int) ($wrong[$b->id]->extra ?? 0), 'stock' => (int) ($stock[$b->id] ?? 0),
        ])->sortByDesc(fn ($row) => $row['in'] + $row['out'])->values()->all();
    }
}
