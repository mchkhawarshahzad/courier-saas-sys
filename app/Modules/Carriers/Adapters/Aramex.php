<?php

namespace App\Modules\Carriers\Adapters;

use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Models\CarrierAccount;
use DOMDocument;
use DOMElement;
use Illuminate\Http\Client\Response;
use SimpleXMLElement;

/** Aramex by its SOAP services: Shipping, Rate Calculator and Tracking. They have no call to cancel a shipment. */
class Aramex extends Worldwide
{
    public const LABEL = 'Aramex';

    public const FIELDS = [
        'system' => self::SYSTEM, 'number' => ['Account number', false, true], 'pin' => ['Account PIN', true, true],
        'entity' => ['Account entity', false, true, 'Three letters, for example DXB.'], 'country' => ['Account country', false, true, 'Two letters, for example AE.'],
        'user' => ['User name', false, true, 'The one you sign in with at aramex.com.'], 'secret' => ['Password', true, true],
        'domestic' => ['Product for domestic parcels', false, false, 'OND if left empty. Ask Aramex for the code of your contract.'],
    ];

    public const CAN = ['rates', 'booking', 'label', 'tracking', 'pickup'];

    public const CASH = true;

    private const SPACE = 'http://ws.aramex.net/ShippingAPI/v1/';

    private const STRINGS = 'http://schemas.microsoft.com/2003/10/Serialization/Arrays';

    private const PRODUCTS = ['PPX' => 'Priority Parcel Express', 'EPX' => 'Economy Parcel Express', 'GPX' => 'Ground Parcel Express', 'PDX' => 'Priority Document Express', 'DDX' => 'Deferred Document Express'];

    /**
     * Aramex gives its list of codes only to customers, and the lists that are passed around contradict each other.
     * So only what it says in plain words counts; all else is shown, and nothing is concluded from it.
     */
    private const GROUPS = [
        'record created' => 'booked', 'shipment created' => 'booked', 'picked up from shipper' => 'transit', 'shipment picked up' => 'transit', 'in transit' => 'transit', 'departed operations facility' => 'transit',
        'received at origin facility' => 'facility', 'received at operations facility' => 'facility', 'received at destination facility' => 'facility', 'out for delivery' => 'out_for_delivery',
        'attempted delivery' => 'failed', 'delivered' => 'delivered', 'shipment delivered' => 'delivered', 'collected by consignee' => 'delivered', 'returned to shipper' => 'returned',
    ];

    public function check(CarrierAccount $account): string
    {
        // Nobody has this number, so the answer is empty unless the credentials are wrong.
        $this->ask($account, 'Tracking', 'TrackShipments', 'ShipmentTrackingRequest', ['Shipments' => ['a:string' => ['1']], 'GetLastTrackingUpdateOnly' => true]);

        return "{$account->credentials['number']} {$account->credentials['entity']}";
    }

    public function rates(CarrierAccount $account, array $parcel): array
    {
        $rates = [];
        $refused = null;

        foreach ($this->products($account, $parcel) as $code => $name) {
            try {
                $total = $this->ask($account, 'RateCalculator', 'CalculateRate', 'RateCalculatorRequest', [
                    'OriginAddress' => $this->address($parcel['sender']), 'DestinationAddress' => $this->address($parcel['receiver']), 'ShipmentDetails' => $this->details([...$parcel, 'service' => $code]),
                ])->TotalAmount;
            } catch (CarrierError $e) {
                if ($e->again) {
                    throw $e;
                }

                $refused ??= $e;

                continue;
            }

            if ((float) $total->Value > 0) {
                $rates[] = ['service' => $code, 'name' => $name, 'total' => (string) $total->Value, 'currency' => (string) $total->CurrencyCode];
            }
        }

        return $rates === [] && $refused ? throw $refused : $rates;
    }

    public function book(CarrierAccount $account, array $parcel, string $key): array
    {
        $now = $this->now();
        $shipment = $this->ask($account, 'Shipping', 'CreateShipments', 'ShipmentCreationRequest', [
            'Shipments' => ['Shipment' => [[
                'Reference1' => $this->short($parcel['order_ref'], 50), 'Shipper' => $this->party($parcel['sender'], $account->credentials['number']), 'Consignee' => $this->party($parcel['receiver']),
                'ShippingDateTime' => $now->format('Y-m-d\TH:i:s'), 'DueDate' => $now->copy()->addDay()->format('Y-m-d\TH:i:s'), 'Comments' => $this->short($parcel['instructions'] ?? '', 200) ?: null, 'Details' => $this->details($parcel),
            ]]],
            'LabelInfo' => self::paperKind(),
        ], $key)->Shipments->ProcessedShipment;

        if ((string) $shipment->HasErrors === 'true') {
            throw new CarrierError($this->notes($shipment) ?? __('The carrier refused.'));
        }

        if (blank((string) $shipment->ID)) {
            throw new CarrierError(__('The answer of the carrier has no number in it.'), true);
        }

        $label = (string) base64_decode((string) $shipment->ShipmentLabel->LabelFileContents);

        return ['number' => (string) $shipment->ID, 'status' => 'booked', ...(str_starts_with($label, '%PDF') ? ['label' => $label] : [])];
    }

    public function label(CarrierAccount $account, string $number): string
    {
        $label = (string) base64_decode((string) $this->ask($account, 'Shipping', 'PrintLabel', 'LabelPrintingRequest', ['ShipmentNumber' => $number, 'OriginEntity' => $account->credentials['entity'], 'LabelInfo' => self::paperKind()])->ShipmentLabel->LabelFileContents);

        return str_starts_with($label, '%PDF') ? $label : throw new CarrierError(__('The label of the carrier could not be read.'));
    }

    public function track(CarrierAccount $account, string $number): array
    {
        $answer = $this->ask($account, 'Tracking', 'TrackShipments', 'ShipmentTrackingRequest', ['Shipments' => ['a:string' => [$number]], 'GetLastTrackingUpdateOnly' => false]);
        $events = [];

        foreach ($answer->xpath('//*[local-name()="TrackingResult"]') ?: [] as $node) {
            $e = $node->children(self::SPACE);
            $words = trim((string) $e->UpdateDescription);
            $comment = trim((string) $e->Comments);
            $events[] = ['at' => (string) $e->UpdateDateTime, 'code' => strtolower(rtrim($words, '. ')), 'words' => $words.($comment !== '' ? ": {$comment}" : ''), 'place' => trim((string) $e->UpdateLocation) ?: null];
        }

        return $this->told($events, self::GROUPS);
    }

    public function pickup(CarrierAccount $account, array $pickup, string $key): string
    {
        [$ready, $close] = $this->window($pickup['date']);

        if ($pickup['lots'] === []) {
            throw new CarrierError(__(':carrier has to know what it picks up. Book a parcel first.', ['carrier' => self::LABEL]));
        }

        $time = 'Y-m-d\TH:i:s';
        $nothing = ['CurrencyCode' => 'USD', 'Value' => 0];

        return (string) $this->ask($account, 'Shipping', 'CreatePickup', 'PickupCreationRequest', ['Pickup' => [
            'PickupAddress' => $this->address($pickup['from']), 'PickupContact' => $this->contact($pickup['from']), 'PickupLocation' => 'Reception', 'PickupDate' => $ready->format($time), 'ReadyTime' => $ready->format($time),
            'LastPickupTime' => $close->format($time), 'ClosingTime' => $close->format($time), 'Comments' => '', 'Reference1' => $this->short($key, 50), 'Vehicle' => '',
            'PickupItems' => ['PickupItemDetail' => array_map(fn ($l) => [
                'ProductGroup' => $l['country'] === $pickup['from']['country'] ? 'DOM' : 'EXP', 'ProductType' => $l['service'], 'NumberOfShipments' => $l['shipments'], 'PackageType' => 'Box', 'Payment' => 'P',
                'ShipmentWeight' => ['Unit' => 'KG', 'Value' => $l['weight']], 'ShipmentVolume' => null, 'NumberOfPieces' => $l['parcels'], 'CashAmount' => $nothing, 'ExtraCharges' => $nothing,
                'ShipmentDimensions' => ['Length' => 0, 'Width' => 0, 'Height' => 0, 'Unit' => 'CM'], 'Comments' => '',
            ], $pickup['lots'])],
            'Status' => 'Ready',
        ]], $key)->ProcessedPickup->ID;
    }

    protected function said(Response $response): ?string
    {
        $xml = @simplexml_load_string($response->body(), options: LIBXML_NONET);

        return $xml === false ? null : (trim((string) ($xml->xpath('//*[local-name()="faultstring"]')[0] ?? '')) ?: null);
    }

    /** @return array{ReportID: int, ReportType: string} the label itself in the answer, not an address of it */
    private static function paperKind(): array
    {
        return ['ReportID' => 9201, 'ReportType' => 'RPT'];
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return array<string, string>
     */
    private function products(CarrierAccount $account, array $parcel): array
    {
        if ($parcel['sender']['country'] === $parcel['receiver']['country']) {
            return [strtoupper($account->credentials['domestic'] ?? null ?: 'OND') => 'Domestic'];
        }

        return array_intersect_key(self::PRODUCTS, array_flip(($parcel['customs']['reason'] ?? null) === 'documents' ? ['PDX', 'DDX'] : ['PPX', 'EPX', 'GPX']));
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function address(array $place): array
    {
        $lines = $this->lines($place, 50);

        return ['Line1' => $lines[0], 'Line2' => $lines[1] ?? '', 'Line3' => $lines[2] ?? '', 'City' => $place['city'], 'StateOrProvinceCode' => $this->region($place) ?? '', 'PostCode' => $place['postal_code'] ?? '', 'CountryCode' => $place['country']];
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function contact(array $place): array
    {
        return ['PersonName' => $this->short($place['name'], 50), 'CompanyName' => $this->short($this->company($place), 50), 'PhoneNumber1' => $this->short($place['phone'], 30), 'PhoneNumber2' => '', 'CellPhone' => $this->short($place['phone'], 30), 'EmailAddress' => $this->short($place['email'] ?? '', 50), 'Type' => ''];
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function party(array $place, ?string $number = null): array
    {
        return [...($number === null ? [] : ['AccountNumber' => $number]), 'PartyAddress' => $this->address($place), 'Contact' => $this->contact($place)];
    }

    /**
     * @param  array<string, mixed>  $parcel
     * @return array<string, mixed> in the order of their description, which counts
     */
    private function details(array $parcel): array
    {
        $c = $parcel['customs'] ?? null;
        $sizes = array_map($this->size(...), $parcel['pieces']);
        $size = fn (?array $s) => ['Length' => $s['length'] ?? 0, 'Width' => $s['width'] ?? 0, 'Height' => $s['height'] ?? 0];
        $weight = ['Unit' => 'KG', 'Value' => $this->weight($parcel)];
        $services = array_filter([isset($parcel['cod_amount']) ? 'CODS' : null, ($c['incoterm'] ?? null) === 'DDP' ? 'FRDM' : null]);

        return [
            'Dimensions' => [...$size(count($sizes) === 1 ? $sizes[0] : null), 'Unit' => 'CM'], 'ActualWeight' => $weight, 'ChargeableWeight' => $weight, 'DescriptionOfGoods' => $this->contents($parcel, 100),
            'GoodsOriginCountry' => $c['items'][0]['origin'] ?? $parcel['sender']['country'], 'NumberOfPieces' => count($parcel['pieces']), 'ProductGroup' => $parcel['sender']['country'] === $parcel['receiver']['country'] ? 'DOM' : 'EXP',
            'ProductType' => $parcel['service'], 'PaymentType' => 'P', 'PaymentOptions' => '', ...($c ? ['CustomsValueAmount' => ['CurrencyCode' => $c['currency'], 'Value' => $this->customsValue($parcel)]] : []),
            ...(isset($parcel['cod_amount']) ? ['CashOnDeliveryAmount' => ['CurrencyCode' => $parcel['currency'], 'Value' => $parcel['cod_amount']]] : []), 'Services' => implode(',', $services),
            ...($c ? ['Items' => ['ShipmentItem' => array_map(fn ($i) => [
                'PackageType' => 'Box', 'Quantity' => (int) $i['quantity'], 'Weight' => ['Unit' => 'KG', 'Value' => (float) $i['weight']], 'CommodityCode' => $i['hs_code'], 'GoodsDescription' => $this->short($i['description'], 100),
                'CountryOfOrigin' => $i['origin'], 'CustomsValue' => ['CurrencyCode' => $c['currency'], 'Value' => bcmul((string) $i['quantity'], (string) $i['unit_value'], 2)],
            ], $c['items'])]] : []),
            ...(count($sizes) > 1 && ! in_array(null, $sizes, true) ? ['PieceDimensions' => ['Dimensions' => array_map(fn ($s, $p) => [...$size($s), 'ActualWeight' => ['Unit' => 'KG', 'Value' => (float) $p['weight']], 'NumberOfPieces' => 1, 'Unit' => 'CM'], $sizes, $parcel['pieces'])]] : []),
        ];
    }

    private function notes(SimpleXMLElement $node): ?string
    {
        return collect($node->xpath('.//*[local-name()="Notification"]/*[local-name()="Message"]') ?: [])->map(fn ($m) => trim((string) $m))->filter()->unique()->implode(' ') ?: null;
    }

    /** @param  array<string, mixed>  $data */
    private function ask(CarrierAccount $account, string $service, string $action, string $element, array $data, string $key = ''): SimpleXMLElement
    {
        $c = $account->credentials;
        $xml = new DOMDocument('1.0', 'UTF-8');
        $envelope = $xml->appendChild($xml->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 's:Envelope'));
        $request = $envelope->appendChild($xml->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 's:Body'))->appendChild($xml->createElementNS(self::SPACE, $element));
        $this->write($request, [
            'ClientInfo' => ['UserName' => $c['user'], 'Password' => $c['secret'], 'Version' => 'v1.0', 'AccountNumber' => $c['number'], 'AccountPin' => $c['pin'], 'AccountEntity' => strtoupper($c['entity']), 'AccountCountryCode' => strtoupper($c['country']), 'Source' => 24, 'PreferredLanguageCode' => 'EN'],
            'Transaction' => ['Reference1' => $key, 'Reference2' => '', 'Reference3' => '', 'Reference4' => '', 'Reference5' => ''], ...$data,
        ]);
        $url = 'https://'.($this->live($account) ? 'ws.aramex.net' : 'ws.dev.aramex.net')."/ShippingAPI.V2/{$service}/Service_1_0.svc";
        $response = $this->call($url, fn ($http) => $http->withHeaders(['SOAPAction' => self::SPACE."Service_1_0/{$action}"])->withBody((string) $xml->saveXML(), 'text/xml; charset=utf-8')->post($url));
        $answer = @simplexml_load_string($response->body(), options: LIBXML_NONET);
        $answer = $answer === false ? null : ($answer->xpath('//*[local-name()="Body"]/*')[0] ?? null)?->children(self::SPACE);

        if ($answer === null) {
            throw new CarrierError(__('The answer of the carrier could not be read.'), true);
        }

        if ((string) $answer->HasErrors === 'true') {
            throw new CarrierError($this->notes($answer) ?? __('The carrier refused.'));
        }

        return $answer;
    }

    /** @param  array<string, mixed>  $data  a list is the same element several times, null is an empty one */
    private function write(DOMElement $into, array $data): void
    {
        foreach ($data as $name => $value) {
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $one) {
                $element = $into->ownerDocument->createElementNS(str_starts_with($name, 'a:') ? self::STRINGS : self::SPACE, $name);
                $into->appendChild($element);

                match (true) {
                    is_array($one) => $this->write($element, $one),
                    $one === null => $element->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'i:nil', 'true'),
                    default => $element->appendChild($into->ownerDocument->createTextNode(is_bool($one) ? ($one ? 'true' : 'false') : (string) $one)),
                };
            }
        }
    }
}
