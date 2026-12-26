<?php

namespace App\Modules\Api\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Period;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Document;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Statement;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Pricing\Quoter;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Everything of the API that is not one shipment. */
class AccountApiController
{
    public function __construct(private readonly Shape $shape) {}

    /** To try a key. */
    public function me(Request $request): JsonResponse
    {
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');

        return response()->json(['data' => ['merchant' => ['code' => $key->merchant->code, 'name' => $key->merchant->business_name], 'key' => ['name' => $key->name, 'scopes' => $key->scopes, 'expires_at' => Shape::time($key->expires_at)]]]);
    }

    public function services(BookingCatalogue $catalogue): JsonResponse
    {
        return response()->json(['data' => $catalogue->services->map(fn (ServiceType $s) => ['code' => $s->code, 'name' => $s->name, 'scope' => $s->scope, 'transit_hours' => $s->transit_hours])->values()]);
    }

    public function branches(Request $request): JsonResponse
    {
        $city = $request->validate(['city' => ['nullable', 'string', 'max:120']])['city'] ?? null;

        return response()->json(['data' => Branch::query()->where('is_active', true)->when($city, fn ($q) => $q->where('city', $city))->orderBy('code')->get()->map($this->shape->branch(...))->values()]);
    }

    /** Places where parcels of this merchant are collected. */
    public function addresses(Request $request): JsonResponse
    {
        return response()->json(['data' => Address::query()->ownedBy($request->user())->places()->get()->map(fn (Address $a) => ['id' => $a->ulid, 'label' => $a->title(), 'is_default' => $a->is_default, ...$a->contact()])->values()]);
    }

    public function rates(Request $request, BookingInput $reader, BookingCatalogue $catalogue, ShipmentBooker $booker): JsonResponse
    {
        $input = $reader->tidy($request->json()->all());
        $rules = BookingRules::rules();
        $place = fn (string $p) => ["{$p}.country" => ['nullable', ...array_slice($rules["{$p}.country"], 1)], "{$p}.city" => $rules["{$p}.city"], "{$p}.postal_code" => $rules["{$p}.postal_code"]];
        $data = Validator::make($input, [
            'service' => ['nullable', 'string', 'max:20'], ...collect($rules)->filter(fn ($r, $k) => str_starts_with($k, 'pieces') || in_array($k, ['cod_amount', 'declared_value', 'insured', 'promo_code'], true))->all(), ...$place('sender'), ...$place('receiver'),
        ], BookingRules::messages(), BookingRules::names())->validate();

        foreach (['sender', 'receiver'] as $party) {
            $data[$party]['country'] ??= $catalogue->tenant->country;
        }

        $services = isset($data['service']) ? $catalogue->services->where('ulid', $reader->service($catalogue, $data['service'])) : $catalogue->services;
        $rates = [];
        $refusal = null;

        foreach ($services as $service) {
            try {
                $quote = $booker->quote([...$data, 'service' => $service->ulid], $request->user(), $catalogue);
                $rates[] = [
                    'service' => $service->code, 'name' => $service->name, 'transit_hours' => $service->transit_hours, 'chargeable_weight' => $quote->chargeableWeight,
                    'charges' => array_map(fn ($c) => ['kind' => $c['kind'], 'description' => Quoter::describe($c['description']), ...Shape::money($c['amount'])], $quote->charges), 'total' => Shape::money($quote->total),
                ];
            } catch (DomainRuleViolation $e) {
                $refusal = $e;
            }
        }

        // Services without a price for this route are left out, but an empty answer has a reason.
        return $rates === [] ? throw ($refusal ?? new DomainRuleViolation('There is no service for this route.')) : response()->json(['data' => $rates]);
    }

    public function pickup(Request $request, MerchantRequests $requests): JsonResponse
    {
        $data = $request->validate([
            'address' => ['nullable', 'string', 'size:26'], 'date' => ['nullable', 'date_format:Y-m-d'], 'window' => ['nullable', Rule::in(Shipment::PICKUP_WINDOWS)], 'parcels' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'shipments' => ['nullable', 'array', 'list', 'max:200'], 'shipments.*' => ['string', 'max:40', 'distinct'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $request->user();

        if (isset($data['date']) && $data['date'] < Period::lastDays(1)->to->toDateString()) {
            throw new DomainRuleViolation(__('The pickup date is in the past.'));
        }

        $numbers = array_map(strtoupper(...), $data['shipments'] ?? []);
        $found = Shipment::query()->visibleTo($user)->whereIn('tracking_no', $numbers)->pluck('ulid', 'tracking_no');

        if ($missing = array_diff($numbers, $found->keys()->all())) {
            throw new DomainRuleViolation('Not among your shipments: '.implode(', ', $missing).'.');
        }

        $asked = $requests->ask($user, 'pickup', array_values($found->all()), [
            'address' => $data['address'] ?? Address::query()->ownedBy($user)->places()->first()?->ulid, 'wanted_date' => $data['date'] ?? null, 'wanted_window' => $data['window'] ?? null,
            'parcels' => $data['parcels'] ?? (count($numbers) ?: null), 'reason' => $data['note'] ?? null,
        ]);

        return response()->json(['data' => $this->shape->request($asked->refresh()->load('shipments', 'address'))], 201);
    }

    public function request(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->shape->request(ShipmentRequest::query()->visibleTo($request->user())->with('shipments', 'address')->where('ulid', $id)->first() ?? abort(404))]);
    }

    public function collections(Request $request): JsonResponse
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'settled' => ['nullable', Rule::in(['true', 'false', '1', '0'])], ...Page::rules()]);

        return Page::of(CashCollection::query()->where('merchant_id', $request->user()->merchant_id)->where('state', '!=', 'reversed')->where('cod_amount', '>', 0)->with('shipment', 'settled.settlement')
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('collected_at', '>=', Page::moment($v)))->when($f['to'] ?? null, fn ($q, $v) => $q->where('collected_at', '<', Page::moment($v)))
            ->when(isset($f['settled']), fn ($q) => filter_var($f['settled'], FILTER_VALIDATE_BOOLEAN) ? $q->whereHas('settled') : $q->whereDoesntHave('settled')), $request, $this->shape->collection(...));
    }

    public function statement(Request $request, Statement $statement): JsonResponse
    {
        $merchant = $request->user()->merchant;
        $currencies = $statement->currencies($merchant);
        $f = $request->validate(['currency' => ['nullable', Rule::in($currencies)], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $last = Period::lastDays(30);
        $period = Period::between($f['from'] ?? $last->from->toDateString(), $f['to'] ?? $last->to->toDateString());

        if ($period->days() > 366 || $period->days() < 1) {
            throw new DomainRuleViolation('Ask for at most one year.');
        }

        $s = $statement->of($merchant, $f['currency'] ?? $currencies[0], $period);

        return response()->json(['data' => [
            'from' => $period->from->toDateString(), 'to' => $period->to->toDateString(), 'opening' => Shape::money($s['opening']), 'closing' => Shape::money($s['closing']),
            'entries' => array_map(fn ($r) => ['date' => substr($r['date'], 0, 10), 'text' => $r['text'], 'reference' => $r['reference'], 'amount' => Shape::money($r['amount']), 'balance' => Shape::money($r['balance'])], $s['rows']),
        ]]);
    }

    public function settlements(Request $request): JsonResponse
    {
        $request->validate(Page::rules());

        return Page::of($this->mine($request), $request, $this->shape->settlement(...));
    }

    public function settlement(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->shape->settlement($this->mine($request)->with('items.collection.shipment', 'items.charge.shipment', 'items.invoice')->where('ulid', $id)->first() ?? abort(404), true)]);
    }

    public function invoices(Request $request): JsonResponse
    {
        $request->validate(Page::rules());

        return Page::of(Invoice::query()->visibleTo($request->user()), $request, $this->shape->invoice(...));
    }

    public function invoice(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->shape->invoice(Invoice::query()->visibleTo($request->user())->with('items.shipment')->where('ulid', $id)->first() ?? abort(404), true)]);
    }

    public function invoicePdf(Request $request, string $id, Document $document): Response
    {
        $invoice = Invoice::query()->visibleTo($request->user())->with('merchant', 'relatesTo', 'items.shipment', 'items.charge')->where('ulid', $id)->first() ?? abort(404);

        return $document->pdf('tenant.invoices.pdf', $invoice->number, ['i' => $invoice]);
    }

    /** @return Builder<Settlement> approved ones only; before that it is internal work */
    private function mine(Request $request): Builder
    {
        return Settlement::query()->where('merchant_id', $request->user()->merchant_id)->whereIn('status', ['approved', 'part_paid', 'completed']);
    }
}
