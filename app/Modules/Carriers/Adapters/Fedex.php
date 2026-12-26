<?php

namespace App\Modules\Carriers\Adapters;

use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Models\CarrierAccount;
use Illuminate\Http\Client\Response;

/** FedEx by its REST APIs: OAuth, Rate, Ship, Track and Pickup, version 1. */
class Fedex extends Worldwide
{
    public const LABEL = 'FedEx';

    public const FIELDS = [
        'system' => self::SYSTEM, 'number' => ['Account number', false, true],
        'key' => ['API key', true, true, 'From a project on developer.fedex.com with the Ship, Rate, Track and Pickup APIs.'], 'secret' => ['Secret key', true, true],
    ];

    public const CAN = ['rates', 'booking', 'label', 'tracking', 'cancellation', 'pickup'];

    /** Codes from the list "Tracking Event Codes" of FedEx. */
    private const GROUPS = [
        'OC' => 'booked', 'PU' => 'transit', 'IP' => 'transit', 'DP' => 'transit', 'IT' => 'transit', 'AR' => 'facility', 'AF' => 'facility', 'CC' => 'transit', 'EA' => 'transit', 'TR' => 'transit',
        'OD' => 'out_for_delivery', 'DE' => 'failed', 'CD' => 'held', 'RS' => 'returning', 'DL' => 'delivered', 'CA' => 'cancelled',
    ];

    public function check(CarrierAccount $account): string
    {
        $this->signIn($account);

        return $account->credentials['number'];
    }

    public function rates(CarrierAccount $account, array $parcel): array
    {
        $answer = $this->ask($account, 'post', '/rate/v1/rates/quotes', [
            'accountNumber' => $this->number($account),
            'requestedShipment' => [
                'shipper' => ['address' => $this->place($parcel['sender'])], 'recipient' => ['address' => $this->place($parcel['receiver'])],
                'pickupType' => 'CONTACT_FEDEX_TO_SCHEDULE', 'packagingType' => 'YOUR_PACKAGING', 'rateRequestType' => ['ACCOUNT'], 'shipDateStamp' => $this->now()->toDateString(),
                ...(isset($parcel['customs']) ? ['customsClearanceDetail' => array_intersect_key($this->customs($parcel), ['dutiesPayment' => 1, 'commodities' => 1])] : []), 'requestedPackageLineItems' => $this->pieces($parcel),
            ],
        ]);
        $rates = [];

        foreach ($answer->json('output.rateReplyDetails') ?? [] as $r) {
            $price = collect((array) ($r['ratedShipmentDetails'] ?? []))->sortBy(fn ($d) => ($d['rateType'] ?? '') === 'ACCOUNT' ? 0 : 1)->first();
            $currency = $price['currency'] ?? $price['shipmentRateDetail']['currency'] ?? null;

            if (isset($price['totalNetCharge']) && $currency !== null) {
                $rates[] = ['service' => $r['serviceType'], 'name' => $r['serviceName'] ?? $r['serviceType'], 'total' => $this->amount($price['totalNetCharge']), 'currency' => $currency];
            }
        }

        return $rates;
    }

    public function book(CarrierAccount $account, array $parcel, string $key): array
    {
        $this->before(fn () => $this->signIn($account));
        $answer = $this->ask($account, 'post', '/ship/v1/shipments', [
            'accountNumber' => $this->number($account), 'labelResponseOptions' => 'LABEL',
            'requestedShipment' => [
                'shipper' => $this->party($parcel['sender']), 'recipients' => [$this->party($parcel['receiver'])], 'shipDatestamp' => $this->now()->toDateString(),
                'pickupType' => 'CONTACT_FEDEX_TO_SCHEDULE', 'serviceType' => $parcel['service'], 'packagingType' => 'YOUR_PACKAGING', 'totalWeight' => $this->weight($parcel),
                'shippingChargesPayment' => ['paymentType' => 'SENDER'], ...(isset($parcel['customs']) ? ['customsClearanceDetail' => $this->customs($parcel)] : []),
                'labelSpecification' => ['imageType' => 'PNG', 'labelStockType' => 'PAPER_4X6'], 'requestedPackageLineItems' => $this->pieces($parcel, $this->short($parcel['order_ref'], 30)),
            ],
        ], $key);
        $shipment = $answer->json('output.transactionShipments.0');

        if (blank($shipment['masterTrackingNumber'] ?? null)) {
            throw new CarrierError(__('The answer of the carrier has no number in it.'), true);
        }

        $labels = array_map(base64_decode(...), array_filter(data_get($shipment, 'pieceResponses.*.packageDocuments.*.encodedLabel') ?? []));
        $rating = $shipment['completedShipmentDetail']['shipmentRating'] ?? [];
        $price = collect((array) ($rating['shipmentRateDetails'] ?? []))->sortBy(fn ($d) => ($d['rateType'] ?? '') === ($rating['actualRateType'] ?? null) ? 0 : 1)->first();

        return [
            'number' => $shipment['masterTrackingNumber'], 'status' => 'booked', ...$this->paper(array_values($labels)),
            ...(isset($price['totalNetCharge'], $price['currency']) ? ['price' => ['amount' => $this->amount($price['totalNetCharge']), 'currency' => $price['currency']]] : []),
        ];
    }

    public function label(CarrierAccount $account, string $number): string
    {
        throw new CarrierError(__(':carrier gives the label only once, when it is booked. Cancel it there and book again.', ['carrier' => self::LABEL]));
    }

    public function track(CarrierAccount $account, string $number): array
    {
        $seen = $this->ask($account, 'post', '/track/v1/trackingnumbers', ['includeDetailedScans' => true, 'trackingInfo' => [['trackingNumberInfo' => ['trackingNumber' => $number]]]])->json('output.completeTrackResults.0.trackResults.0');

        if (isset($seen['error'])) {
            return str_contains((string) ($seen['error']['code'] ?? ''), 'NOTFOUND') ? $this->unseen() : throw new CarrierError((string) ($seen['error']['message'] ?? $seen['error']['code'] ?? ''));
        }

        $events = array_map(fn ($e) => ['at' => $e['date'], 'code' => $e['eventType'] ?? '', 'words' => trim(($e['eventDescription'] ?? '').(filled($e['exceptionDescription'] ?? null) ? ": {$e['exceptionDescription']}" : '')), 'place' => $e['scanLocation']['city'] ?? null], $seen['scanEvents'] ?? []);

        return $this->told($events, self::GROUPS, (int) ($seen['packageDetails']['undeliveredCount'] ?? 0) === 0, $seen['deliveryDetails']['receivedByName'] ?? null);
    }

    public function cancel(CarrierAccount $account, string $number, string $reason, string $key): string
    {
        return $this->ask($account, 'put', '/ship/v1/shipments/cancel', ['accountNumber' => $this->number($account), 'trackingNumber' => $number, 'deletionControl' => 'DELETE_ALL_PACKAGES'], $key)->json('output.cancelledShipment') === true ? 'accepted' : 'declined';
    }

    public function pickup(CarrierAccount $account, array $pickup, string $key): string
    {
        [$ready, $close] = $this->window($pickup['date']);

        return 'PRN '.$this->ask($account, 'post', '/pickup/v1/pickups', [
            'associatedAccountNumber' => $this->number($account), 'carrierCode' => 'FDXE', 'packageCount' => $pickup['parcels'],
            // The Z is part of their format; the time is that of the place.
            'originDetail' => ['pickupLocation' => $this->party($pickup['from']), 'readyDateTimestamp' => $ready->format('Y-m-d\TH:i:s\Z'), 'customerCloseTime' => $close->format('H:i:s')],
        ], $key)->json('output.pickupConfirmationCode');
    }

    protected function said(Response $response): ?string
    {
        return collect((array) $response->json('errors'))->pluck('message')->filter()->implode(' ') ?: null;
    }

    /** @return array{value: string} */
    private function number(CarrierAccount $account): array
    {
        return ['value' => $account->credentials['number']];
    }

    /** @param  float|int|string|array<string, mixed>  $value */
    private function amount(float|int|string|array $value): string
    {
        return (string) (is_array($value) ? $value['amount'] : $value);
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function address(array $place): array
    {
        return ['streetLines' => $this->lines($place, 35), ...$this->place($place)];
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed> prices depend on this much of an address
     */
    private function place(array $place): array
    {
        return array_filter(['city' => $this->short($place['city'], 35), 'stateOrProvinceCode' => $this->region($place), 'postalCode' => $this->short($place['postal_code'] ?? '', 10), 'countryCode' => $place['country']], filled(...));
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function party(array $place): array
    {
        return ['address' => $this->address($place), 'contact' => array_filter(['personName' => $this->short($place['name'], 35), 'companyName' => $this->short($place['company'] ?? '', 35), 'phoneNumber' => substr((string) preg_replace('/\D/', '', $place['phone']), 0, 15), 'emailAddress' => $this->short($place['email'] ?? '', 80)], filled(...))];
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return list<array<string, mixed>>
     */
    private function pieces(array $parcel, ?string $reference = null): array
    {
        return array_map(fn ($p) => array_filter([
            'weight' => ['units' => 'KG', 'value' => (float) $p['weight']], 'dimensions' => ($size = $this->size($p)) ? [...$size, 'units' => 'CM'] : null,
            'customerReferences' => $reference === null ? null : [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => $reference]],
        ]), $parcel['pieces']);
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return array<string, mixed>
     */
    private function customs(array $parcel): array
    {
        $c = $parcel['customs'];
        $money = fn (string $amount) => ['amount' => (float) $amount, 'currency' => $c['currency']];

        return [
            'isDocumentOnly' => $c['reason'] === 'documents', 'totalCustomsValue' => $money($this->customsValue($parcel)), 'dutiesPayment' => ['paymentType' => $c['incoterm'] === 'DDP' ? 'SENDER' : 'RECIPIENT'],
            'commercialInvoice' => ['shipmentPurpose' => ['sale' => 'SOLD', 'gift' => 'GIFT', 'sample' => 'SAMPLE', 'repair' => 'REPAIR_AND_RETURN', 'personal' => 'PERSONAL_EFFECTS'][$c['reason']] ?? 'NOT_SOLD', 'termsOfSale' => $c['incoterm']],
            'commodities' => array_map(fn ($i) => [
                'description' => $this->short($i['description'], 450), 'harmonizedCode' => $i['hs_code'], 'countryOfManufacture' => $i['origin'], 'numberOfPieces' => 1, 'quantity' => (int) $i['quantity'], 'quantityUnits' => 'PCS',
                'weight' => ['units' => 'KG', 'value' => (float) $i['weight']], 'unitPrice' => $money((string) $i['unit_value']), 'customsValue' => $money(bcmul((string) $i['quantity'], (string) $i['unit_value'], 2)),
            ], $c['items']),
        ];
    }

    private function signIn(CarrierAccount $account): string
    {
        return $this->token($account, function () use ($account) {
            $answer = $this->call($this->host($account).'/oauth/token', fn ($http) => $http->asForm()->post($this->host($account).'/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $account->credentials['key'], 'client_secret' => $account->credentials['secret']]));

            return [(string) $answer->json('access_token'), (int) $answer->json('expires_in')];
        });
    }

    private function host(CarrierAccount $account): string
    {
        return $this->live($account) ? 'https://apis.fedex.com' : 'https://apis-sandbox.fedex.com';
    }

    /** @param  array<string, mixed>  $data */
    private function ask(CarrierAccount $account, string $method, string $path, array $data, ?string $key = null): Response
    {
        $url = $this->host($account).$path;
        $token = $this->signIn($account);

        return $this->call($url, fn ($http) => $http->withToken($token)->withHeaders(['X-locale' => 'en_US', ...($key === null ? [] : ['x-customer-transaction-id' => $key])])->{$method}($url, $data));
    }
}
