<?php

namespace App\Modules\Reports\Reports;

use App\Core\Money\Money;
use App\Modules\Reports\ReportFilters;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** A report with one row per shipment. */
abstract class ShipmentReport extends Report
{
    private const ALL = [
        'number' => ['Tracking number'], 'booked' => ['Booked', 'time'], 'reference' => ['Order reference'], 'merchant' => ['Merchant'], 'service' => ['Service'],
        'origin' => ['Origin'], 'destination' => ['Destination'], 'location' => ['Now at'], 'city' => ['To city'], 'pieces' => ['Pieces', 'number'], 'weight' => ['Weight (kg)', 'number'],
        'cod' => ['COD', 'money'], 'total' => ['Charges', 'money'], 'status' => ['Status'], 'expected' => ['Expected', 'time'], 'delivered' => ['Delivered', 'time'],
        'changed' => ['Since', 'time'], 'attempts' => ['Attempts', 'number'], 'remarks' => ['Last remark'], 'age' => ['Age (days)', 'number'], 'late' => ['Days late', 'number'], 'on_time' => ['On time'],
    ];

    /** @return Builder<Shipment> */
    abstract protected function query(ReportFilters $filters): Builder;

    /** @return list<string> */
    abstract protected function fields(): array;

    public function columns(): array
    {
        return array_combine($this->fields(), array_map(fn ($f) => self::ALL[$f], $this->fields()));
    }

    public function rows(ReportFilters $filters): iterable
    {
        foreach ($this->loaded($filters)->lazyByIdDesc(1000) as $shipment) {
            yield $this->row($shipment);
        }
    }

    public function count(ReportFilters $filters): int
    {
        return $this->query($filters)->count();
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        return array_values($this->loaded($filters)->orderByDesc('shipments.id')->forPage($page, $size)->get()->map(fn (Shipment $s) => $this->row($s))->all());
    }

    /** @return Builder<Shipment> */
    private function loaded(ReportFilters $filters): Builder
    {
        $fields = $this->fields();

        return $this->query($filters)->with(['merchant', 'service', 'origin', 'destination', 'location'])->select('shipments.*')
            ->when(in_array('attempts', $fields, true), fn ($q) => $q->withCount(['events as attempts' => fn ($q) => $q->where('category', 'failed')->where('kind', 'status')]))
            ->when(in_array('remarks', $fields, true), fn ($q) => $q->addSelect(['last_remark' => DB::table('shipment_events')->select('remarks')
                ->whereColumn('shipment_events.shipment_id', 'shipments.id')->whereNotNull('remarks')->orderByDesc('id')->limit(1)]));
    }

    /** @return array<string, mixed> */
    private function row(Shipment $s): array
    {
        $row = ['_ulid' => $s->ulid];

        foreach ($this->fields() as $field) {
            $row[$field] = match ($field) {
                'number' => $s->tracking_no, 'booked' => $s->created_at, 'reference' => $s->order_ref, 'merchant' => $s->merchant?->business_name, 'service' => $s->service->name,
                'origin' => $s->origin->code, 'destination' => $s->destination?->code, 'location' => $s->location?->code, 'city' => $s->receiver_city,
                'pieces' => $s->piece_count, 'weight' => $s->chargeable_weight, 'cod' => $s->money('cod_amount'), 'total' => $s->money('total_amount'),
                'status' => app(StatusMachine::class)->statuses()->get($s->status)?->label, 'expected' => $s->expected_delivery_at, 'delivered' => $s->delivered_at,
                'changed' => $s->status_changed_at, 'attempts' => (int) $s->getAttribute('attempts'), 'remarks' => $s->getAttribute('last_remark'),
                'age' => (int) $s->created_at->diffInDays(now()), 'late' => $s->expected_delivery_at ? max(0, (int) $s->expected_delivery_at->diffInDays($s->delivered_at ?? now())) : null,
                'on_time' => $s->delivered_at && $s->expected_delivery_at ? ($s->delivered_at->lessThanOrEqualTo($s->expected_delivery_at) ? __('Yes') : __('No')) : null,
                default => null,
            };
        }

        return $row;
    }

    /**
     * Amounts in different currencies are never added together.
     *
     * @param  Builder<Shipment>  $query
     */
    protected function sum(Builder $query, string $column): string
    {
        $sums = $query->toBase()->selectRaw("currency, SUM({$column}) AS amount")->groupBy('currency')->orderBy('currency')->get();

        return $sums->map(fn ($row) => Money::of($row->amount, $row->currency)->format())->join(' + ') ?: '–';
    }

    public static function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '–' : number_format($part / $whole * 100, 1).'%';
    }
}
