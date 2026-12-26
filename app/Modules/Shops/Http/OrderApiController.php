<?php

namespace App\Modules\Shops\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Api\Http\BookingInput;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\ShopOrders;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Orders of a merchant's own website. */
class OrderApiController
{
    private const FIELDS = ['shop', 'id', 'number', 'receiver', 'items', 'weight', 'cod_amount', 'currency', 'service', 'note'];

    public function __construct(private readonly ShopOrders $orders) {}

    public function store(Request $request, BookingInput $input): JsonResponse
    {
        $given = $request->json()->all();

        if ($unknown = array_diff(array_keys($given), self::FIELDS)) {
            throw ValidationException::withMessages(array_fill_keys(array_map(strval(...), $unknown), ['This field is not known.']));
        }

        // Only the shape is checked. What is missing for a booking is a reason to wait, not to refuse.
        $o = Validator::make($input->tidy($given), [
            'shop' => ['nullable', 'string', 'max:26'], 'id' => ['required', 'string', 'max:100'], 'number' => ['nullable', 'string', 'max:80'], 'receiver' => ['required', 'array:name,company,phone,email,line1,line2,city,state,postal_code,country'], 'receiver.*' => ['nullable', 'string', 'max:191'],
            'items' => ['nullable', 'array', 'max:200'], 'items.*' => ['array:name,quantity'], 'items.*.name' => ['required', 'string', 'max:300'], 'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'], 'weight' => ['nullable', 'regex:/^\d{1,5}(\.\d{1,3})?\z/'],
            'cod_amount' => ['nullable', 'regex:/^\d{1,13}(\.\d{1,4})?\z/'], 'currency' => ['nullable', 'string', 'size:3'], 'service' => ['nullable', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:500'],
        ])->validate();
        $shop = $this->shop($request, $o['shop'] ?? null);
        $cod = $o['cod_amount'] ?? '0';
        $order = $this->orders->take($shop, [
            'external_id' => $o['id'], 'number' => $o['number'] ?? $o['id'], 'status' => 'open', 'ordered_at' => now()->toIso8601String(), 'currency' => strtoupper($o['currency'] ?? $shop->merchant->currency ?? $shop->tenant->currency),
            'total' => $cod, 'due' => $cod, 'method' => (float) $cod > 0 ? 'cod' : '', 'paid' => (float) $cod <= 0, 'cancelled' => false, 'weight' => $o['weight'] ?? null, 'note' => $o['note'] ?? null, 'service' => $o['service'] ?? null,
            'items' => array_map(fn ($i) => ['name' => $i['name'], 'quantity' => (int) $i['quantity']], $o['items'] ?? []), 'receiver' => $o['receiver'],
        ]) ?? throw new DomainRuleViolation('This order cannot be taken.');

        return response()->json(['data' => $this->shape($order->refresh())], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->shape($this->find($request, $id))]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $order = $this->find($request, $id);
        $this->orders->take($order->integration, [...($order->data ?? ['method' => '', 'status' => 'open', 'paid' => true]), 'external_id' => $order->external_id, 'number' => $order->number, 'cancelled' => true]);

        return response()->json(['data' => $this->shape($order->refresh())]);
    }

    private function shop(Request $request, ?string $id): Integration
    {
        $mine = $this->mine($request)->with('merchant', 'tenant')->where('is_active', true)->when($id, fn ($q) => $q->where('ulid', $id))->limit(2)->get();

        return match (true) {
            $mine->isEmpty() => throw new DomainRuleViolation('Add your website as a shop in the portal first.'),
            $mine->count() > 1 => throw new DomainRuleViolation('You have several shops of your own. Name one with "shop".'),
            default => $mine->first(),
        };
    }

    /** @return Builder<Integration> */
    private function mine(Request $request): Builder
    {
        return Integration::query()->where('merchant_id', $request->user()->merchant_id)->where('provider', 'custom')->whereNull('removed_at');
    }

    private function find(Request $request, string $id): IntegrationOrder
    {
        return IntegrationOrder::query()->with('integration', 'shipment')->whereIn('integration_id', $this->mine($request)->select('id'))->where('ulid', $id)->first() ?? abort(404);
    }

    /** @return array<string, ?string> */
    private function shape(IntegrationOrder $o): array
    {
        return ['id' => $o->ulid, 'order_id' => $o->external_id, 'number' => $o->number, 'state' => $o->state, 'reason' => $o->reason, 'shipment' => $o->shipment?->tracking_no];
    }
}
