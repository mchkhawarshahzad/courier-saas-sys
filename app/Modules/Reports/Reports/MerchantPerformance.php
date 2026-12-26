<?php

namespace App\Modules\Reports\Reports;

use App\Core\Money\Money;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Reports\ReportFilters;
use Illuminate\Support\Collection;

class MerchantPerformance extends Report
{
    public function key(): string
    {
        return 'merchants';
    }

    public function title(): string
    {
        return 'Merchant performance';
    }

    public function text(): string
    {
        return 'What each merchant sent in the period, how it was delivered and what it brought in. Merchants without a shipment are left out.';
    }

    public function columns(): array
    {
        return [
            'merchant' => ['Merchant'], 'booked' => ['Booked', 'number'], 'charges' => ['Charges', 'money'], 'delivered' => ['Delivered', 'number'], 'on_time' => ['On time'],
            'failed' => ['Failed attempts', 'number'], 'returned' => ['Returned', 'number'], 'return_rate' => ['Return rate'], 'open' => ['Open now', 'number'],
        ];
    }

    public function rows(ReportFilters $filters): iterable
    {
        return $this->all($filters);
    }

    public function count(ReportFilters $filters): int
    {
        return count($this->all($filters));
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        return array_slice($this->all($filters), ($page - 1) * $size, $size);
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = collect($this->all($filters));

        return ['Merchants' => $rows->count(), 'Booked' => (int) $rows->sum('booked'), 'Delivered' => (int) $rows->sum('delivered'), 'Returned' => (int) $rows->sum('returned'), 'Open now' => (int) $rows->sum('open')];
    }

    /** @return list<array<string, mixed>> largest sender first */
    private function all(ReportFilters $filters): array
    {
        $per = fn ($query): Collection => $query->whereNotNull('shipments.merchant_id')->toBase()->selectRaw('shipments.merchant_id AS m, COUNT(*) AS n')->groupBy('m')->pluck('n', 'm');
        $delivered = fn () => $filters->during($filters->shipments(), 'shipments.delivered_at');
        $booked = $per($filters->booked());
        $done = $per($delivered());
        $punctual = $per($delivered()->whereColumn('delivered_at', '<=', 'expected_delivery_at'));
        $failed = $per($filters->during($filters->shipments()->join('shipment_events as e', fn ($j) => $j->on('e.shipment_id', '=', 'shipments.id')->on('e.tenant_id', '=', 'shipments.tenant_id'))->where('e.category', 'failed')->where('e.kind', 'status'), 'e.occurred_at'));
        $returned = $per($filters->during($filters->shipments()->where('category', 'returned'), 'shipments.closed_at'));
        $open = $per($filters->shipments()->whereNull('closed_at'));
        $money = $filters->booked()->whereNotNull('shipments.merchant_id')->toBase()->selectRaw('shipments.merchant_id AS m, currency, SUM(total_amount) AS amount')->groupBy('m', 'currency')->orderBy('currency')->get()->groupBy('m');
        $n = fn (Collection $counts, int $id) => (int) ($counts[$id] ?? 0);
        $ids = collect([$booked, $done, $failed, $returned])->flatMap(fn (Collection $c) => $c->keys())->unique();

        return Merchant::query()->visibleTo($filters->user)->whereIn('id', $ids)->orderBy('business_name')->get()->toBase()->map(fn (Merchant $m) => [
            '_merchant' => $m->ulid, 'merchant' => $m->business_name, 'booked' => $n($booked, $m->id),
            // Different currencies are listed, never added.
            'charges' => collect($money[$m->id] ?? [])->map(fn ($row) => Money::of($row->amount, $row->currency)->format())->join(' + ') ?: '–',
            'delivered' => $n($done, $m->id), 'on_time' => ShipmentReport::percent($n($punctual, $m->id), $n($done, $m->id)), 'failed' => $n($failed, $m->id),
            'returned' => $n($returned, $m->id), 'return_rate' => ShipmentReport::percent($n($returned, $m->id), $n($returned, $m->id) + $n($done, $m->id)), 'open' => $n($open, $m->id),
        ])->sortByDesc(fn ($row) => $row['booked'] + $row['delivered'])->values()->all();
    }
}
