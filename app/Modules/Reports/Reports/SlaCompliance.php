<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use App\Modules\Sla\Models\ShipmentSla;
use App\Modules\Sla\Models\SlaPolicy;
use Illuminate\Support\Facades\DB;

/** Compares when it happened with when it was due, and does not use the alerts: a missed alert must not improve the figures. */
class SlaCompliance extends ListReport
{
    public function key(): string
    {
        return 'sla';
    }

    public function title(): string
    {
        return 'Promises kept';
    }

    public function text(): string
    {
        return 'Shipments whose promised time was in the period. Time on hold and closed days are taken out as each promise says. Cancelled and returned ones are left out.';
    }

    public function advanced(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return ['promise' => ['Promise'], 'what' => ['What'], 'due' => ['Due', 'number'], 'kept' => ['Kept', 'number'], 'missed' => ['Missed', 'number'], 'open' => ['Of them not delivered', 'number'], 'share' => ['Kept in percent'], 'delay' => ['Average delay in hours']];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Due' => (int) $rows->sum('due'), 'Kept' => (int) $rows->sum('kept'), 'Missed' => (int) $rows->sum('missed'), 'Kept in percent' => ShipmentReport::percent((int) $rows->sum('kept'), (int) $rows->sum('due'))];
    }

    protected function all(ReportFilters $filters): array
    {
        $rows = DB::query()->fromSub(
            $filters->during(ShipmentSla::query(), 'shipment_slas.due_at')->join('shipments as s', 's.id', '=', 'shipment_slas.shipment_id')->leftJoin('sla_policies as p', 'p.id', '=', 'shipment_slas.sla_policy_id')
                ->whereIn('shipment_slas.shipment_id', $filters->shipments()->select('shipments.id'))->where('shipment_slas.state', '!=', 'void')
                ->select(['p.id as policy', 'p.name', 'shipment_slas.kind', 'shipment_slas.due_at', 'shipment_slas.held_at'])->selectRaw("IF(s.category = 'lost', NULL, shipment_slas.ended_at) AS ended") // Lost is never in time.
                ->toBase(), 'x')
            // Not due yet, or waiting on hold: nothing is decided.
            ->where(fn ($q) => $q->whereNotNull('ended')->orWhere('due_at', '<', now()))->where(fn ($q) => $q->whereNotNull('ended')->orWhereNull('held_at')->orWhereColumn('held_at', '>', 'due_at'))
            ->groupBy('policy', 'name', 'kind')->orderBy('name')->orderBy('kind')
            ->selectRaw('name, kind, COUNT(*) AS due, SUM(ended IS NOT NULL AND ended <= due_at) AS kept, SUM(ended IS NULL) AS open, AVG(IF(ended > due_at, TIMESTAMPDIFF(MINUTE, due_at, ended), NULL)) AS delay')->get();

        return $rows->map(fn ($r) => [
            'promise' => $r->name ?? '–', 'what' => __(SlaPolicy::KINDS[$r->kind]), 'due' => (int) $r->due, 'kept' => (int) $r->kept, 'missed' => (int) $r->due - (int) $r->kept, 'open' => (int) $r->open,
            'share' => ShipmentReport::percent((int) $r->kept, (int) $r->due), 'delay' => $r->delay === null ? '–' : number_format((float) $r->delay / 60, 1),
        ])->all();
    }
}
