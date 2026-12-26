<?php

namespace App\Modules\Carriers\Adapters;

use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Models\CarrierAccount;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

/** DHL Express by the MyDHL API. It has no call to cancel a shipment: what is never handed over is not charged. */
class Dhl extends Worldwide
{
    public const LABEL = 'DHL Express';

    public const FIELDS = [
        'system' => self::SYSTEM, 'number' => ['Account number', false, true, 'The one shipments are charged to.'],
        'key' => ['User name', true, true, 'From the MyDHL API on developer.dhl.com.'], 'secret' => ['Password', true, true],
    ];

    public const CAN = ['rates', 'booking', 'label', 'tracking', 'pickup'];

    /** Checkpoints of DHL Express. */
    private const GROUPS = [
        'PU' => 'transit', 'PL' => 'transit', 'DF' => 'transit', 'TR' => 'transit', 'CR' => 'transit', 'AF' => 'facility', 'AR' => 'facility', 'WC' => 'out_for_delivery', 'OK' => 'delivered',
        'NH' => 'failed', 'BA' => 'failed', 'CA' => 'failed', 'CM' => 'failed', 'RD' => 'failed', 'OH' => 'held', 'CD' => 'held', 'UD' => 'held', 'RT' => 'returning',
    ];

    public function check(CarrierAccount $account): string
    {
        $this->ask($account, 'get', '/address-validate', ['type' => 'pickup', 'countryCode' => 'DE', 'postalCode' => '53113', 'cityName' => 'Bonn']);

        return $account->credentials['number'];
    }

    public function rates(CarrierAccount $account, array $parcel): array
    {
        $c = $parcel['customs'] ?? null;
        $answer = $this->ask($account, 'post', '/rates', [
            'customerDetails' => ['shipperDetails' => $this->address($parcel['sender']), 'receiverDetails' => $this->address($parcel['receiver'])], 'accounts' => $this->account($account),
            'plannedShippingDateAndTime' => $this->moment($this->now()->addHour()), 'unitOfMeasurement' => 'metric', 'isCustomsDeclarable' => $c !== null && $c['reason'] !== 'documents',
            ...($c ? ['monetaryAmount' => [['typeCode' => 'declaredValue', 'value' => (float) $this->customsValue($parcel), 'currency' => $c['currency']]]] : []), 'packages' => $this->pieces($parcel),
        ]);
        $rates = [];

        foreach ($answer->json('products') ?? [] as $p) {
            // Without a price it is only offered on request.
            if ($price = $this->price($p['totalPrice'] ?? [])) {
                $rates[] = ['service' => $p['productCode'], 'name' => ucwords(strtolower($p['productName'] ?? $p['productCode'])), 'total' => $price['amount'], 'currency' => $price['currency']];
            }
        }

        return $rates;
    }

    public function book(CarrierAccount $account, array $parcel, string $key): array
    {
        $c = $parcel['customs'] ?? null;
        $goods = $c && $c['reason'] !== 'documents';
        $answer = $this->ask($account, 'post', '/shipments', [
            'plannedShippingDateAndTime' => $this->moment($this->now()->addHour()), 'pickup' => ['isRequested' => false], 'productCode' => $parcel['service'], 'getRateEstimates' => true, 'accounts' => $this->account($account),
            ...(($c['incoterm'] ?? null) === 'DDP' ? ['valueAddedServices' => [['serviceCode' => 'DD']]] : []),
            'outputImageProperties' => ['encodingFormat' => 'pdf', 'imageOptions' => [['typeCode' => 'label', 'templateName' => 'ECOM26_84_001']]],
            'customerReferences' => [['value' => $this->short($parcel['order_ref'], 35), 'typeCode' => 'CU']],
            'customerDetails' => ['shipperDetails' => $this->party($parcel['sender']), 'receiverDetails' => $this->party($parcel['receiver'])],
            'content' => [
                'packages' => $this->pieces($parcel), 'isCustomsDeclarable' => (bool) $goods, 'description' => $this->contents($parcel, 70), 'incoterm' => $c['incoterm'] ?? 'DAP', 'unitOfMeasurement' => 'metric',
                ...($goods ? ['declaredValue' => (float) $this->customsValue($parcel), 'declaredValueCurrency' => $c['currency'], 'exportDeclaration' => $this->declaration($c)] : []),
            ],
        ], $key);

        if (blank($number = $answer->json('shipmentTrackingNumber'))) {
            throw new CarrierError(__('The answer of the carrier has no number in it.'), true);
        }

        $label = (string) base64_decode(collect((array) $answer->json('documents'))->firstWhere('typeCode', 'label')['content'] ?? '');
        $price = $this->price($answer->json('shipmentCharges') ?? []);

        return ['number' => $number, 'status' => 'booked', ...(str_starts_with($label, '%PDF') ? ['label' => $label] : []), ...($price ? ['price' => $price] : [])];
    }

    public function label(CarrierAccount $account, string $number): string
    {
        throw new CarrierError(__(':carrier gives the label only once, when it is booked. Cancel it there and book again.', ['carrier' => self::LABEL]));
    }

    public function track(CarrierAccount $account, string $number): array
    {
        try {
            $seen = $this->ask($account, 'get', '/shipments/'.rawurlencode($number).'/tracking', ['trackingView' => 'all-checkpoints', 'levelOfView' => 'shipment'])->json('shipments.0') ?? [];
        } catch (CarrierError $e) {
            return $e->status === 404 ? $this->unseen() : throw $e;
        }

        $events = array_map(fn ($e) => ['at' => trim("{$e['date']} ".($e['time'] ?? '').' '.($e['GMTOffset'] ?? '')), 'code' => $e['typeCode'] ?? '', 'words' => trim($e['description'] ?? ''), 'place' => $e['serviceArea'][0]['description'] ?? null], $seen['events'] ?? []);

        return $this->told($events, self::GROUPS, true, collect((array) ($seen['events'] ?? []))->pluck('signedBy')->filter()->first());
    }

    public function pickup(CarrierAccount $account, array $pickup, string $key): string
    {
        [$ready, $close] = $this->window($pickup['date']);

        if ($pickup['waiting'] === []) {
            throw new CarrierError(__(':carrier has to know what it picks up. Book a parcel first.', ['carrier' => self::LABEL]));
        }

        return implode(', ', $this->ask($account, 'post', '/pickups', [
            'plannedPickupDateAndTime' => $this->moment($ready), 'closeTime' => $close->format('H:i'), 'accounts' => $this->account($account),
            'remark' => __(':count parcels', ['count' => $pickup['parcels']]), 'customerDetails' => ['shipperDetails' => $this->party($pickup['from'])],
            'shipmentDetails' => array_map(fn ($w) => ['productCode' => $w['service'], 'isCustomsDeclarable' => $w['country'] !== $pickup['from']['country'], 'unitOfMeasurement' => 'metric', 'shipmentTrackingNumber' => $w['number'], 'packages' => $this->pieces($w)], $pickup['waiting']),
        ], $key)->json('dispatchConfirmationNumbers') ?? []);
    }

    protected function said(Response $response): ?string
    {
        return trim(implode(' ', array_filter([$response->json('detail') ?? $response->json('message') ?? $response->json('title'), ...array_filter((array) $response->json('additionalDetails'), is_string(...))], is_string(...)))) ?: null;
    }

    /**
     * @param  list<array<string, mixed>>  $prices
     * @return array{amount: string, currency: string}|null in the money of the bill
     */
    private function price(array $prices): ?array
    {
        $price = collect($prices)->sortBy(fn ($p) => ($p['currencyType'] ?? '') === 'BILLC' ? 0 : 1)->first(fn ($p) => ($p['price'] ?? 0) > 0 && filled($p['priceCurrency'] ?? null));

        return $price ? ['amount' => (string) $price['price'], 'currency' => $price['priceCurrency']] : null;
    }

    /** @return list<array{typeCode: string, number: string}> */
    private function account(CarrierAccount $account): array
    {
        return [['typeCode' => 'shipper', 'number' => $account->credentials['number']]];
    }

    private function moment(Carbon $at): string
    {
        return $at->format('Y-m-d\TH:i:s \G\M\TP');
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, string>
     */
    private function address(array $place): array
    {
        $lines = $this->lines($place, 45);

        return ['postalCode' => $this->short($place['postal_code'] ?? '', 12), 'cityName' => $this->short($place['city'], 45), 'countryCode' => $place['country'], ...array_filter(['provinceCode' => $place['country'] === 'US' || $place['country'] === 'CA' ? $this->region($place) : null, 'addressLine1' => $lines[0] ?? '', 'addressLine2' => $lines[1] ?? '', 'addressLine3' => $lines[2] ?? ''], filled(...))];
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function party(array $place): array
    {
        return ['postalAddress' => $this->address($place), 'contactInformation' => array_filter(['email' => $this->short($place['email'] ?? '', 70), 'phone' => $this->short($place['phone'], 70), 'companyName' => $this->short($this->company($place), 100), 'fullName' => $this->short($place['name'], 255)], filled(...))];
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return list<array<string, mixed>>
     */
    private function pieces(array $parcel): array
    {
        return array_map(fn ($p) => ['weight' => (float) $p['weight'], 'dimensions' => $this->size($p) ?? throw new CarrierError(__(':carrier needs the length, width and height of every piece.', ['carrier' => self::LABEL]))], $parcel['pieces']);
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function declaration(array $c): array
    {
        $kind = ['sample' => 'sample', 'gift' => 'gift', 'return' => 'return_to_origin', 'repair' => 'warranty_replacement', 'personal' => 'personal_belongings_or_personal_use'][$c['reason']] ?? 'commercial_purpose_or_sale';

        return [
            'lineItems' => array_map(fn ($i, $n) => [
                'number' => $n + 1, 'description' => $this->short($i['description'], 512), 'price' => (float) $i['unit_value'], 'quantity' => ['value' => (int) $i['quantity'], 'unitOfMeasurement' => 'PCS'],
                ...(filled($i['hs_code']) ? ['commodityCodes' => [['typeCode' => 'outbound', 'value' => $i['hs_code']]]] : []), 'exportReasonType' => 'permanent', 'manufacturerCountry' => $i['origin'],
                'weight' => ['netValue' => (float) $i['weight'], 'grossValue' => (float) $i['weight']],
            ], $c['items'], array_keys($c['items'])),
            'invoice' => ['number' => $this->short($c['invoice_number'], 35), 'date' => $c['invoice_date']], 'exportReasonType' => $kind, 'shipmentType' => in_array($c['reason'], ['gift', 'personal'], true) ? 'personal' : 'commercial',
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function ask(CarrierAccount $account, string $method, string $path, array $data, ?string $key = null): Response
    {
        $url = 'https://express.api.dhl.com/mydhlapi'.($this->live($account) ? '' : '/test').$path;

        // Their references have 28 to 36 characters.
        return $this->call($url, fn ($http) => $http->withBasicAuth($account->credentials['key'], $account->credentials['secret'])->withHeaders($key === null ? [] : ['Message-Reference' => str_pad(substr($key, 0, 36), 28, '0')])->{$method}($url, $data));
    }
}
