<?php

namespace App\Modules\Api\Http;

use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierEvent;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Models\SettlementItem;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentCharge;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\TenantContext;
use DateTimeInterface;

/** What the API shows of each thing. Fields are only ever added within a version; openapi.php describes them. */
class Shape
{
    public function __construct(private readonly StatusMachine $machine, private readonly TenantContext $context) {}

    /** @return array{amount: string, currency: string} exact, with four decimals */
    public static function money(Money $money): array
    {
        return ['amount' => $money->amount(), 'currency' => $money->currency];
    }

    public static function time(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : gmdate('Y-m-d\TH:i:s\Z', $at->getTimestamp());
    }

    /** @return array<string, mixed> */
    public function shipment(Shipment $s): array
    {
        $party = fn (string $p) => collect(['name', 'company', 'phone', 'email', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'])->mapWithKeys(fn ($k) => [$k => $s->getAttribute("{$p}_{$k}")])->all();

        return [
            'number' => $s->tracking_no, 'airway_bill' => $s->awb_no, 'order_ref' => $s->order_ref, 'source' => $s->source, 'service' => $s->service->code,
            'status' => $s->status, 'status_label' => $this->label($s->status), 'status_group' => $s->category->value, 'status_changed_at' => self::time($s->status_changed_at),
            'created_at' => self::time($s->created_at), 'expected_delivery_at' => self::time($s->expected_delivery_at), 'delivered_at' => self::time($s->delivered_at),
            'sender' => $party('sender'), 'receiver' => $party('receiver'),
            'pieces' => $s->pieces->map(fn (ShipmentPiece $p) => ['barcode' => $p->barcode, ...$p->only(['weight', 'length', 'width', 'height', 'contents'])])->all(),
            'weight' => ['actual' => $s->actual_weight, 'volumetric' => $s->volumetric_weight, 'chargeable' => $s->chargeable_weight],
            'payment_method' => $s->payment_method, 'cash_on_delivery' => self::money($s->money('cod_amount')), 'declared_value' => self::money($s->money('declared_value')),
            'charges' => $s->charges->map(fn (ShipmentCharge $c) => ['kind' => $c->kind, 'description' => $c->description, ...self::money(Money::of($c->amount, $c->currency))])->all(),
            'total' => self::money($s->money('total_amount')),
            'tracking_url' => $this->context->tenantOrFail()->url('/track?n='.$s->tracking_no),
        ];
    }

    /** @return array<string, mixed> only what the public tracking page shows too */
    public function tracking(Shipment $s): array
    {
        return [
            'number' => $s->tracking_no, 'status' => $s->status, 'status_label' => $this->label($s->status), 'status_group' => $s->category->value,
            'expected_delivery_at' => self::time($s->expected_delivery_at), 'delivered_at' => self::time($s->delivered_at),
            'events' => $s->events->where('is_public', true)->map(fn (ShipmentEvent $e) => ['status' => $e->to_status, 'status_label' => $this->label($e->to_status), 'status_group' => $e->category->value, 'at' => self::time($e->occurred_at), 'city' => $e->branch->city ?? $e->place])->values()->all(),
            'movements' => $s->carrierEvents->reject(fn (CarrierEvent $e) => in_array($e->group, ['booked', 'cancelled'], true))->map(fn (CarrierEvent $e) => ['at' => self::time($e->happened_at), 'text' => $e->words, 'place' => $e->place])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function request(ShipmentRequest $r): array
    {
        return [
            'id' => $r->ulid, 'kind' => $r->kind, 'status' => $r->status, 'shipments' => $r->shipments->pluck('tracking_no')->all(), 'address' => $r->address?->ulid,
            'date' => $r->wanted_date?->toDateString(), 'window' => $r->wanted_window, 'parcels' => $r->parcels, 'reason' => $r->reason, 'reply' => $r->reply, 'created_at' => self::time($r->created_at),
        ];
    }

    /** @return array<string, mixed> */
    public function branch(Branch $b): array
    {
        return [
            'code' => $b->code, 'name' => $b->name, 'phone' => $b->phone, 'line1' => $b->line1, 'line2' => $b->line2, 'city' => $b->city, 'state' => $b->state, 'postal_code' => $b->postal_code, 'country' => $b->country,
            'latitude' => $b->latitude, 'longitude' => $b->longitude,
            'opening_hours' => $b->opening_hours === null ? null : (object) $b->opening_hours,
        ];
    }

    /** @return array<string, mixed> */
    public function collection(CashCollection $c): array
    {
        return [
            'id' => $c->ulid, 'shipment' => $c->shipment->tracking_no, 'order_ref' => $c->shipment->order_ref, 'collected_at' => self::time($c->collected_at), 'cash_on_delivery' => self::money($c->money('cod_amount')),
            'state' => $c->state, 'settlement' => $c->settled?->settlement?->number,
        ];
    }

    /** @return array<string, mixed> */
    public function settlement(Settlement $s, bool $items = false): array
    {
        $data = [
            'id' => $s->ulid, 'number' => $s->number, 'state' => $s->status, 'approved_at' => self::time($s->approved_at), 'completed_at' => self::time($s->completed_at),
            'collected' => self::money($s->money('gross')), 'deductions' => self::money($s->money('deductions')), 'net' => self::money($s->money('net')), 'paid' => self::money($s->money('paid')),
        ];

        return $items ? [...$data, 'items' => $s->items->reject(fn (SettlementItem $i) => $i->is_void)->map(fn (SettlementItem $i): array => [
            'kind' => $i->kind, 'reference' => $i->collection->shipment->tracking_no ?? $i->charge->shipment->tracking_no ?? $i->invoice?->number, 'description' => $i->description, ...self::money(Money::of($i->amount, $s->currency)),
        ])->values()->all()] : $data;
    }

    /** @return array<string, mixed> */
    public function invoice(Invoice $i, bool $items = false): array
    {
        $data = [
            'id' => $i->ulid, 'number' => $i->number, 'kind' => $i->kind, 'issued_on' => $i->issued_on->toDateString(), 'due_on' => $i->due_on?->toDateString(),
            'net' => self::money(Money::of($i->net, $i->currency)), 'tax' => self::money(Money::of($i->tax, $i->currency)), 'total' => self::money(Money::of($i->total, $i->currency)), 'settled' => self::money(Money::of($i->settled, $i->currency)),
        ];

        return $items ? [...$data, 'items' => $i->items->map(fn ($x) => ['description' => $x->description, 'shipment' => $x->shipment?->tracking_no, ...self::money(Money::of($x->amount, $i->currency))])->all()] : $data;
    }

    private function label(string $status): string
    {
        return $this->machine->statuses()[$status]->label ?? $status;
    }
}
