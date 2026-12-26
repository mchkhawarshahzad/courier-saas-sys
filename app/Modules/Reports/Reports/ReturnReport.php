<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Reports\ReportFilters;
use App\Modules\Returns\Models\ShipmentReturn;
use Illuminate\Database\Eloquent\Builder;

class ReturnReport extends Report
{
    public function key(): string
    {
        return 'returns';
    }

    public function title(): string
    {
        return 'Returns';
    }

    public function text(): string
    {
        return 'Returns asked for in the period, why, and what became of them.';
    }

    public function columns(): array
    {
        return [
            'number' => ['Tracking number'], 'asked' => ['Asked for', 'time'], 'kind' => ['Kind'], 'reason' => ['Reason'], 'merchant' => ['Merchant'], 'state' => ['Status'],
            'done' => ['Completed', 'time'], 'days' => ['Days', 'number'], 'charge' => ['Return charge', 'money'], 'answer' => ['Confirmation'], 'remarks' => ['Note'],
        ];
    }

    public function rows(ReportFilters $filters): iterable
    {
        foreach ($this->query($filters)->with('shipment.merchant')->lazyByIdDesc(500) as $return) {
            yield $this->row($return);
        }
    }

    public function count(ReportFilters $filters): int
    {
        return $this->query($filters)->count();
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        return array_values($this->query($filters)->with('shipment.merchant')->orderByDesc('id')->forPage($page, $size)->get()->map(fn (ShipmentReturn $r) => $this->row($r))->all());
    }

    public function summary(ReportFilters $filters): array
    {
        $states = $this->query($filters)->toBase()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $days = $this->query($filters)->toBase()->selectRaw('AVG(TIMESTAMPDIFF(HOUR, created_at, completed_at)) / 24 AS d')->value('d');
        $top = $this->query($filters)->toBase()->selectRaw('reason, COUNT(*) AS n')->groupBy('reason')->orderByDesc('n')->value('reason');
        $booked = $filters->booked()->whereNull('parent_id')->count();

        return [
            'Returns' => (int) $states->sum(), 'Completed' => (int) ($states['completed'] ?? 0), 'Share of bookings' => ShipmentReport::percent((int) $states->sum(), $booked),
            'Average time' => $days === null ? '–' : number_format((float) $days, 1).' d', 'Most frequent reason' => $top ? __(ShipmentReturn::REASONS[$top]) : '–',
        ];
    }

    /** @return Builder<ShipmentReturn> */
    private function query(ReportFilters $filters): Builder
    {
        return $filters->during(ShipmentReturn::query(), 'returns.created_at')->whereIn('returns.shipment_id', $filters->shipments()->select('shipments.id'));
    }

    /** @return array<string, mixed> */
    private function row(ShipmentReturn $r): array
    {
        return [
            '_ulid' => $r->shipment->ulid, 'number' => $r->shipment->tracking_no, 'asked' => $r->created_at, 'kind' => __(ShipmentReturn::KINDS[$r->kind]), 'reason' => __(ShipmentReturn::REASONS[$r->reason]),
            'merchant' => $r->shipment->merchant?->business_name, 'state' => __(ShipmentReturn::STATES[$r->status][0]), 'done' => $r->completed_at,
            'days' => $r->completed_at ? (int) $r->created_at->diffInDays($r->completed_at) : null, 'charge' => $r->money(), 'answer' => $r->merchant_answer ? __(ShipmentReturn::ANSWERS[$r->merchant_answer][0]) : null, 'remarks' => $r->note,
        ];
    }
}
