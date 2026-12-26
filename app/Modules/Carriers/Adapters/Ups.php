<?php

namespace App\Modules\Carriers\Adapters;

use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Models\CarrierAccount;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/** UPS by its REST APIs: OAuth, Rating, Shipping, Tracking and Pickup. */
class Ups extends Worldwide
{
    public const LABEL = 'UPS';

    public const FIELDS = [
        'system' => self::SYSTEM, 'number' => ['Account number', false, true, 'Six letters and digits.'],
        'key' => ['Client ID', true, true, 'From an app on developer.ups.com with Rating, Shipping, Tracking and Pickup.'], 'secret' => ['Client secret', true, true],
    ];

    public const CAN = ['rates', 'booking', 'label', 'tracking', 'cancellation', 'pickup'];

    private const SERVICES = [
        '01' => 'Next Day Air', '02' => '2nd Day Air', '03' => 'Ground', '07' => 'Worldwide Express', '08' => 'Worldwide Expedited', '11' => 'Standard', '12' => '3 Day Select', '13' => 'Next Day Air Saver',
        '14' => 'Next Day Air Early', '17' => 'Worldwide Economy DDU', '54' => 'Worldwide Express Plus', '59' => '2nd Day Air A.M.', '65' => 'Worldwide Saver', '70' => 'Access Point Economy', '72' => 'Worldwide Economy DDP', '74' => 'Express 12:00',
    ];

    /** Types of the tracking. An exception (X) can be anything, so its words are shown and nothing is concluded. */
    private const GROUPS = ['M' => 'booked', 'P' => 'transit', 'I' => 'transit', 'O' => 'out_for_delivery', 'RS' => 'returning', 'D' => 'delivered', 'MV' => 'cancelled'];

    public function check(CarrierAccount $account): string
    {
        $this->signIn($account);

        return $account->credentials['number'];
    }

    public function rates(CarrierAccount $account, array $parcel): array
    {
        $c = $parcel['customs'] ?? null;
        $answer = $this->ask($account, 'post', '/api/rating/v2409/Shop', ['RateRequest' => ['Request' => ['RequestOption' => 'Shop'], 'Shipment' => [
            'Shipper' => [...$this->place($parcel['sender'], false), 'ShipperNumber' => $account->credentials['number']], 'ShipTo' => $this->place($parcel['receiver'], false), 'ShipFrom' => $this->place($parcel['sender'], false),
            'PaymentDetails' => $this->payment($account, $parcel), 'ShipmentRatingOptions' => ['NegotiatedRatesIndicator' => 'Y'],
            'Package' => $this->pieces($parcel, 'PackagingType'), ...($c ? ['InvoiceLineTotal' => ['CurrencyCode' => $c['currency'], 'MonetaryValue' => $this->customsValue($parcel)]] : []),
        ]]]);

        return array_map(function ($r) {
            $price = $r['NegotiatedRateCharges']['TotalCharge'] ?? $r['TotalCharges'];

            return ['service' => $r['Service']['Code'], 'name' => self::SERVICES[$r['Service']['Code']] ?? ($r['Service']['Description'] ?? '' ?: $r['Service']['Code']), 'total' => $price['MonetaryValue'], 'currency' => $price['CurrencyCode']];
        }, $this->list($answer->json('RateResponse.RatedShipment')));
    }

    public function book(CarrierAccount $account, array $parcel, string $key): array
    {
        $this->before(fn () => $this->signIn($account));
        $c = $parcel['customs'] ?? null;
        $goods = $c && $c['reason'] !== 'documents';
        $answer = $this->ask($account, 'post', '/api/shipments/v2409/ship', ['ShipmentRequest' => [
            'Request' => ['RequestOption' => 'nonvalidate', 'TransactionReference' => ['CustomerContext' => $key]],
            'Shipment' => [
                'Description' => $this->contents($parcel), ...($c && ! $goods ? ['DocumentsOnlyIndicator' => ''] : []),
                'Shipper' => [...$this->place($parcel['sender']), 'ShipperNumber' => $account->credentials['number']], 'ShipTo' => $this->place($parcel['receiver']), 'ShipFrom' => $this->place($parcel['sender']),
                'PaymentInformation' => $this->payment($account, $parcel), 'ShipmentRatingOptions' => ['NegotiatedRatesIndicator' => ''],
                // Inside the United States a reference belongs to each package.
                ...($parcel['sender']['country'] === 'US' && $parcel['receiver']['country'] === 'US' ? [] : ['ReferenceNumber' => [['Value' => $this->short($parcel['order_ref'], 35)]]]),
                'Service' => ['Code' => $parcel['service']], 'Package' => $this->pieces($parcel, 'Packaging'),
                ...($goods ? ['ShipmentServiceOptions' => ['InternationalForms' => $this->invoice($parcel)], 'InvoiceLineTotal' => ['CurrencyCode' => $c['currency'], 'MonetaryValue' => (string) max(1, (int) ceil((float) $this->customsValue($parcel)))]] : []),
            ],
            'LabelSpecification' => ['LabelImageFormat' => ['Code' => 'GIF'], 'HTTPUserAgent' => 'Mozilla/4.5', 'LabelStockSize' => ['Height' => '6', 'Width' => '4']],
        ]], $key);
        $result = $answer->json('ShipmentResponse.ShipmentResults');

        if (blank($result['ShipmentIdentificationNumber'] ?? null)) {
            throw new CarrierError(__('The answer of the carrier has no number in it.'), true);
        }

        $labels = array_filter(array_map(fn ($p) => (string) base64_decode($p['ShippingLabel']['GraphicImage'] ?? ''), $this->list($result['PackageResults'] ?? [])));
        $price = $result['NegotiatedRateCharges']['TotalCharge'] ?? $result['ShipmentCharges']['TotalCharges'] ?? null;

        return ['number' => $result['ShipmentIdentificationNumber'], 'status' => 'booked', ...$this->paper(array_values($labels)), ...($price ? ['price' => ['amount' => $price['MonetaryValue'], 'currency' => $price['CurrencyCode']]] : [])];
    }

    public function label(CarrierAccount $account, string $number): string
    {
        throw new CarrierError(__(':carrier gives the label only once, when it is booked. Cancel it there and book again.', ['carrier' => self::LABEL]));
    }

    public function track(CarrierAccount $account, string $number): array
    {
        try {
            $packages = $this->ask($account, 'get', '/api/track/v1/details/'.rawurlencode($number), ['locale' => 'en_US'])->json('trackResponse.shipment.0.package') ?? [];
        } catch (CarrierError $e) {
            return $e->status === 404 ? $this->unseen() : throw $e;
        }

        $first = $packages[0] ?? [];
        $complete = array_filter($packages, fn ($p) => ($p['activity'][0]['status']['type'] ?? null) !== 'D') === [] && count($packages) >= (int) ($first['packageCount'] ?? 1);
        $events = array_map(fn ($a) => [
            'at' => isset($a['gmtDate'], $a['gmtTime']) ? "{$a['gmtDate']} {$a['gmtTime']} UTC" : "{$a['date']} ".implode(':', str_split(str_pad($a['time'] ?? '', 6, '0', STR_PAD_LEFT), 2)),
            'code' => trim($a['status']['type'] ?? ''), 'words' => trim($a['status']['description'] ?? ''), 'place' => $a['location']['address']['city'] ?? null,
        ], $first['activity'] ?? []);

        return $this->told($events, self::GROUPS, $complete, $first['deliveryInformation']['receivedBy'] ?? null);
    }

    public function cancel(CarrierAccount $account, string $number, string $reason, string $key): string
    {
        return (string) $this->ask($account, 'delete', '/api/shipments/v2409/void/cancel/'.rawurlencode($number), [])->json('VoidShipmentResponse.SummaryResult.Status.Code') === '1' ? 'accepted' : 'declined';
    }

    public function pickup(CarrierAccount $account, array $pickup, string $key): string
    {
        [$ready, $close] = $this->window($pickup['date']);
        $from = $pickup['from'];

        if ($pickup['lots'] === []) {
            throw new CarrierError(__(':carrier has to know what it picks up. Book a parcel first.', ['carrier' => self::LABEL]));
        }

        return 'PRN '.$this->ask($account, 'post', '/api/pickupcreation/v2409/pickup', ['PickupCreationRequest' => [
            'Request' => ['TransactionReference' => ['CustomerContext' => $key]], 'RatePickupIndicator' => 'N',
            'Shipper' => ['Account' => ['AccountNumber' => $account->credentials['number'], 'AccountCountryCode' => $from['country']]],
            'PickupDateInfo' => ['CloseTime' => $close->format('Hi'), 'ReadyTime' => $ready->format('Hi'), 'PickupDate' => $ready->format('Ymd')],
            'PickupAddress' => array_filter(['CompanyName' => $this->short($from['name'], 27), 'ContactName' => $this->short($from['name'], 22), 'AddressLine' => $this->lines($from, 73, 1), 'City' => $this->short($from['city'], 50), 'StateProvince' => $this->region($from, 5),
                'PostalCode' => $this->postcode($from, 8), 'CountryCode' => $from['country'], 'ResidentialIndicator' => 'N', 'Phone' => ['Number' => $this->phone($from)]], filled(...)),
            'AlternateAddressIndicator' => 'N', 'OverweightIndicator' => 'N', 'PaymentMethod' => '01',
            'PickupPiece' => array_map(fn ($l) => ['ServiceCode' => str_pad($l['service'], 3, '0', STR_PAD_LEFT), 'Quantity' => (string) $l['parcels'], 'DestinationCountryCode' => $l['country'], 'ContainerCode' => '01'], $pickup['lots']),
        ]], $key)->json('PickupCreationResponse.PRN');
    }

    protected function said(Response $response): ?string
    {
        return collect((array) $response->json('response.errors'))->pluck('message')->filter()->implode(' ') ?: null;
    }

    /**
     * One of something comes as an object instead of a list.
     *
     * @return list<array<string, mixed>>
     */
    private function list(mixed $value): array
    {
        return ! is_array($value) || $value === [] ? [] : (array_is_list($value) ? $value : [$value]);
    }

    /** @param  array<string, mixed>  $place */
    private function phone(array $place): string
    {
        return substr((string) preg_replace('/\D/', '', $place['phone']), 0, 15);
    }

    /** @param  array<string, mixed>  $place */
    private function postcode(array $place, int $most = 9): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9]/', '', $place['postal_code'] ?? ''), 0, $most);
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function place(array $place, bool $contact = true): array
    {
        return [
            'Name' => $this->short($this->company($place), 35), ...($contact ? ['AttentionName' => $this->short($place['name'], 35), 'Phone' => ['Number' => $this->phone($place)]] : []),
            'Address' => array_filter(['AddressLine' => $this->lines($place, 35), 'City' => $this->short($place['city'], 30), 'StateProvinceCode' => $this->region($place, 5), 'PostalCode' => $this->postcode($place), 'CountryCode' => $place['country']], filled(...)),
        ];
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return array<string, mixed> we pay the way, and with DDP the duties too
     */
    private function payment(CarrierAccount $account, array $parcel): array
    {
        return ['ShipmentCharge' => array_map(fn ($type) => ['Type' => $type, 'BillShipper' => ['AccountNumber' => $account->credentials['number']]], ($parcel['customs']['incoterm'] ?? null) === 'DDP' ? ['01', '02'] : ['01'])];
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return list<array<string, mixed>>
     */
    private function pieces(array $parcel, string $packaging): array
    {
        return array_map(function ($p) use ($parcel, $packaging) {
            $size = $this->size($p);

            return array_filter([
                'Description' => $packaging === 'Packaging' ? $this->contents($parcel) : null, $packaging => ['Code' => '02'],
                'Dimensions' => $size ? ['UnitOfMeasurement' => ['Code' => 'CM', 'Description' => 'Centimeters'], 'Length' => (string) $size['length'], 'Width' => (string) $size['width'], 'Height' => (string) $size['height']] : null,
                'PackageWeight' => ['UnitOfMeasurement' => ['Code' => 'KGS', 'Description' => 'Kilograms'], 'Weight' => (string) max(0.1, ceil((float) $p['weight'] * 10) / 10)],
            ]);
        }, $parcel['pieces']);
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return array<string, mixed>
     */
    private function invoice(array $parcel): array
    {
        $c = $parcel['customs'];
        $to = $this->place($parcel['receiver']);

        return [
            'FormType' => ['01'], 'InvoiceNumber' => $this->short($c['invoice_number'], 35), 'InvoiceDate' => str_replace('-', '', $c['invoice_date']),
            // They have no code for DPU, the newest of the terms.
            ...($c['incoterm'] === 'DPU' ? [] : ['TermsOfShipment' => $c['incoterm']]),
            'ReasonForExport' => ['sale' => 'SALE', 'gift' => 'GIFT', 'sample' => 'SAMPLE', 'return' => 'RETURN', 'repair' => 'REPAIR'][$c['reason']] ?? 'PERSONAL', 'CurrencyCode' => $c['currency'],
            'Contacts' => ['SoldTo' => $to],
            'Product' => array_map(fn ($i) => [
                'Description' => array_values(array_filter(array_map(trim(...), mb_str_split($this->short($i['description'], 105), 35)))), 'CommodityCode' => $i['hs_code'], 'OriginCountryCode' => $i['origin'],
                'Unit' => ['Number' => (string) (int) $i['quantity'], 'UnitOfMeasurement' => ['Code' => 'PCS'], 'Value' => (string) $i['unit_value']],
            ], $c['items']),
        ];
    }

    private function signIn(CarrierAccount $account): string
    {
        return $this->token($account, function () use ($account) {
            $url = $this->host($account).'/security/v1/oauth/token';
            $answer = $this->call($url, fn ($http) => $http->asForm()->withBasicAuth($account->credentials['key'], $account->credentials['secret'])->withHeaders(['x-merchant-id' => $account->credentials['number']])->post($url, ['grant_type' => 'client_credentials']));

            return [(string) $answer->json('access_token'), (int) $answer->json('expires_in')];
        });
    }

    private function host(CarrierAccount $account): string
    {
        return $this->live($account) ? 'https://onlinetools.ups.com' : 'https://wwwcie.ups.com';
    }

    /** @param  array<string, mixed>  $data */
    private function ask(CarrierAccount $account, string $method, string $path, array $data, ?string $key = null): Response
    {
        $url = $this->host($account).$path;
        $token = $this->signIn($account);

        return $this->call($url, fn ($http) => $http->withToken($token)->withHeaders(['transId' => $key ?? (string) Str::ulid(), 'transactionSrc' => 'courier'])->{$method}($url, $data));
    }
}
