<?php

namespace Tests\Feature;

use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Handovers;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Partners\Models\Partner;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Finance;
use Tests\TestCase;

/** DHL, FedEx, UPS and Aramex. The answers here are written after their official descriptions, not recorded from them. */
class WorldwideCarriersTest extends TestCase
{
    use Finance, RefreshDatabase;

    private const SECRETS = ['system' => 'test', 'number' => 'A1B2C3', 'key' => 'the-key', 'secret' => 'the-secret'];

    private const ARAMEX = ['system' => 'test', 'number' => '20016', 'pin' => '331421', 'entity' => 'LHE', 'country' => 'PK', 'user' => 'us@example.com', 'secret' => 'the-secret'];

    private const LAHORE = ['name' => 'Alpha Couriers', 'phone' => '+92 42 5550100', 'line1' => '12 Mall Road', 'city' => 'Lahore', 'postal_code' => '54000', 'country' => 'PK'];

    private const DUBAI = ['name' => 'Sara Khan', 'company' => 'Khan Trading', 'phone' => '+971 4 5550101', 'line1' => 'Office 1204, Al Fattan Currency House, Tower Two, Happiness Street', 'line2' => 'DIFC', 'city' => 'Dubai', 'country' => 'AE'];

    private Tenant $t;

    /** @var list<Request> */
    private array $sent = [];

    /** @var array<string, mixed>|null */
    private ?array $answers = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->t = $this->tenant('alpha');
        $this->travelTo('2026-11-02 08:00:00');
    }

    /** @param  array<string, mixed>  $answers  part of the address (and "METHOD ") => answer */
    private function answers(array $answers): void
    {
        $this->sent = [];
        $first = $this->answers === null;
        $this->answers = $answers;
        $first && Http::fake(function (Request $r) {
            $this->sent[] = $r;

            foreach ($this->answers ?? [] as $part => $answer) {
                if (str_contains($r->method().' '.$r->url(), $part)) {
                    return $answer instanceof \Closure ? $answer($r) : (is_string($answer) ? Http::response($answer, 200, ['Content-Type' => 'text/xml']) : Http::response($answer));
                }
            }

            return Http::response(['message' => 'No such address.'], 404);
        });
    }

    private function account(string $carrier, array $change = []): CarrierAccount
    {
        return $this->in($this->t, fn () => CarrierAccount::create(['carrier' => $carrier, 'name' => $carrier, 'credentials' => $carrier === 'aramex' ? self::ARAMEX : self::SECRETS, ...$change]));
    }

    /** @template T @param  callable(CarrierAdapter): T  $do @return T */
    private function use(CarrierAccount $account, callable $do): mixed
    {
        return $this->in($this->t, fn () => $do($account->adapter()));
    }

    /** @return array<string, mixed> */
    private function abroad(array $change = []): array
    {
        return array_replace_recursive(['service' => '65', 'order_ref' => 'ALP-1', 'currency' => 'PKR', 'sender' => self::LAHORE, 'receiver' => self::DUBAI, 'declared_value' => '5101.00',
            'pieces' => [['weight' => '1.250', 'length' => '30.5', 'width' => '20', 'height' => '10', 'contents' => 'Clothes'], ['weight' => '0.55', 'length' => '20', 'width' => '20', 'height' => '10']],
            'customs' => ['incoterm' => 'DAP', 'reason' => 'sale', 'currency' => 'USD', 'invoice_number' => 'INV-1', 'invoice_date' => '2026-11-02', 'sender_tax_number' => null, 'receiver_tax_number' => null, 'note' => null, 'items' => [
                ['description' => 'Cotton T-shirts', 'hs_code' => '61091000', 'origin' => 'PK', 'quantity' => 3, 'weight' => '1.200', 'unit_value' => '9.0000'],
                ['description' => 'Leather belts', 'hs_code' => '420330', 'origin' => 'CN', 'quantity' => 2, 'weight' => '0.600', 'unit_value' => '12.5000'],
            ]]], $change);
    }

    /** @return array<string, mixed> */
    private function home(array $change = []): array
    {
        $parcel = $this->abroad(['receiver' => ['city' => 'Karachi', 'country' => 'PK'], ...$change]);
        unset($parcel['customs']);

        return $parcel;
    }

    private static function picture(): string
    {
        $image = imagecreatetruecolor(600, 400);
        ob_start();
        imagegif($image);

        return base64_encode((string) ob_get_clean());
    }

    /** @return array{0: string, 1: string} the last request's address and body */
    private function last(): array
    {
        $r = end($this->sent);

        return [$r->method().' '.$r->url(), $r->body()];
    }

    private function pages(string $pdf): int
    {
        $this->assertStringStartsWith('%PDF', $pdf);

        return (int) preg_match_all('~/Type\s*/Page\b~', $pdf);
    }

    public function test_ups(): void
    {
        $account = $this->account('ups');
        $package = fn (string $n, array $more = []) => ['trackingNumber' => $n, 'packageCount' => 2, 'activity' => [
            ['status' => ['type' => 'D', 'code' => 'FS', 'description' => 'DELIVERED '], 'location' => ['address' => ['city' => 'DUBAI']], 'gmtDate' => '20261102', 'gmtTime' => '07:00:00'],
            ['status' => ['type' => 'X', 'description' => 'The receiver was not available.'], 'location' => ['address' => ['city' => 'DUBAI']], 'gmtDate' => '20261101', 'gmtTime' => '09:00:00'],
            ['status' => ['type' => 'I', 'description' => 'Departed from Facility'], 'location' => ['address' => ['city' => 'LAHORE']], 'date' => '20261030', 'time' => '090000'],
        ], 'deliveryInformation' => ['receivedBy' => 'KHAN'], ...$more];
        $packages = [$package('1Z1'), $package('1Z2', ['activity' => [['status' => ['type' => 'I']]]])];
        $this->answers([
            '/oauth/token' => ['access_token' => 'token-1', 'expires_in' => '14399'],
            '/Shop' => ['RateResponse' => ['RatedShipment' => ['Service' => ['Code' => '65', 'Description' => ''], 'TotalCharges' => ['CurrencyCode' => 'USD', 'MonetaryValue' => '80.00'], 'NegotiatedRateCharges' => ['TotalCharge' => ['CurrencyCode' => 'USD', 'MonetaryValue' => '61.20']]]]],
            'DELETE ' => ['VoidShipmentResponse' => ['SummaryResult' => ['Status' => ['Code' => '1', 'Description' => 'Voided']]]],
            '/ship' => ['ShipmentResponse' => ['ShipmentResults' => ['ShipmentIdentificationNumber' => '1Z1', 'ShipmentCharges' => ['TotalCharges' => ['CurrencyCode' => 'USD', 'MonetaryValue' => '61.20']], 'PackageResults' => [['TrackingNumber' => '1Z1', 'ShippingLabel' => ['GraphicImage' => self::picture()]], ['TrackingNumber' => '1Z2', 'ShippingLabel' => ['GraphicImage' => self::picture()]]]]]],
            '/track/v1/details/NEW' => fn () => Http::response(['response' => ['errors' => [['code' => '151044', 'message' => 'No tracking information available']]]], 404),
            '/track/v1/details' => function () use (&$packages) {
                return Http::response(['trackResponse' => ['shipment' => [['package' => $packages]]]]);
            },
            '/pickup' => ['PickupCreationResponse' => ['PRN' => '2929602E9CP']],
        ]);
        $this->assertSame('A1B2C3', $this->use($account, fn ($a) => $a->check($account)));
        $this->assertSame([['service' => '65', 'name' => 'Worldwide Saver', 'total' => '61.20', 'currency' => 'USD']], $this->use($account, fn ($a) => $a->rates($account, $this->abroad())));
        $booked = $this->use($account, fn ($a) => $a->book($account, $this->abroad(['customs' => ['incoterm' => 'DDP']]), '01KBOOKINGKEY0000000000000'));
        $this->assertSame(['1Z1', ['amount' => '61.20', 'currency' => 'USD'], 2], [$booked['number'], $booked['price'], $this->pages($booked['label'])]);
        [$url, $body] = $this->last();
        $this->assertStringStartsWith('POST https://wwwcie.ups.com/', $url);
        $shipment = json_decode($body, true)['ShipmentRequest']['Shipment'];
        $this->assertSame(['01', '02'], array_column($shipment['PaymentInformation']['ShipmentCharge'], 'Type'), 'Paid duties are ours to pay.');
        $this->assertSame([['31', '20', '10'], '1.3', '52'], [[$shipment['Package'][0]['Dimensions']['Length'], $shipment['Package'][0]['Dimensions']['Width'], $shipment['Package'][0]['Dimensions']['Height']], $shipment['Package'][0]['PackageWeight']['Weight'], $shipment['InvoiceLineTotal']['MonetaryValue']]);
        $this->use($account, fn ($a) => $a->book($account, $this->home(), '01KBOOKINGKEY0000000000001'));
        $this->use($account, fn ($a) => $a->book($account, $this->abroad(['customs' => ['reason' => 'documents']]), '01KBOOKINGKEY0000000000002'));
        $this->assertStringNotContainsString('InternationalForms', $this->last()[1]);

        $seen = $this->use($account, fn ($a) => $a->track($account, '1Z1'));
        $this->assertSame(['transit', null, null], array_column($seen['events'], 'group'), 'One of two pieces is not a delivery.');
        $packages[1] = $package('1Z2');
        $seen = $this->use($account, fn ($a) => $a->track($account, '1Z1'));
        $this->assertSame(['DELIVERED', 'delivered', 'KHAN'], [$seen['status'], $seen['group'], $seen['events'][2]['recipient']]);
        $this->assertSame([], $this->use($account, fn ($a) => $a->track($account, 'NEW'))['events']);
        $this->assertSame('accepted', $this->use($account, fn ($a) => $a->cancel($account, '1Z1', 'Not needed', 'c-1')));
        $this->assertStringContainsString('2929602E9CP', $this->use($account, fn ($a) => $a->pickup($account, $this->pickup('65'), 'p-1')));
        $this->assertCount(1, array_filter($this->sent, fn ($r) => str_contains($r->url(), 'oauth')), 'Signed in once.');
        $this->assertStringNotContainsString('token-1', (string) json_encode(DB::table('carrier_accounts')->get()));
    }

    /** @return array<string, mixed> */
    private function pickup(string $service): array
    {
        return ['date' => '2026-11-03', 'parcels' => 3, 'shipments' => ['1'], 'lots' => [['service' => $service, 'country' => 'AE', 'shipments' => 2, 'parcels' => 3, 'weight' => 4.5]], 'waiting' => [['number' => '9356579890', 'service' => $service, 'country' => 'AE', 'pieces' => $this->abroad()['pieces']]], 'from' => self::LAHORE];
    }

    public function test_fedex(): void
    {
        $account = $this->account('fedex', ['credentials' => ['number' => '740561073'] + self::SECRETS]);
        $scan = fn (string $type, string $words, string $at) => ['date' => $at, 'eventType' => $type, 'eventDescription' => $words, 'exceptionDescription' => '', 'scanLocation' => ['city' => 'DUBAI']];
        $tracks = ['scanEvents' => [$scan('DL', 'Delivered', '2026-11-02T10:00:00+04:00'), $scan('OD', 'On FedEx vehicle for delivery', '2026-11-02T08:00:00+04:00'), $scan('PU', 'Picked up', '2026-10-30T08:00:00+05:00')], 'deliveryDetails' => ['receivedByName' => 'S.KHAN']];
        $this->answers([
            '/oauth/token' => ['access_token' => 'token-1', 'expires_in' => 3599],
            '/rates/quotes' => ['output' => ['rateReplyDetails' => [['serviceType' => 'INTERNATIONAL_PRIORITY', 'serviceName' => 'FedEx International Priority®', 'ratedShipmentDetails' => [['rateType' => 'LIST', 'totalNetCharge' => 99.5, 'currency' => 'USD'], ['rateType' => 'ACCOUNT', 'totalNetCharge' => 71.25, 'currency' => 'USD']]]]]],
            '/shipments/cancel' => ['output' => ['cancelledShipment' => true]],
            '/ship/v1/shipments' => ['output' => ['transactionShipments' => [['masterTrackingNumber' => '794953555571', 'pieceResponses' => [['packageDocuments' => [['contentType' => 'LABEL', 'encodedLabel' => self::picture()]]], ['packageDocuments' => [['contentType' => 'LABEL', 'encodedLabel' => self::picture()]]]],
                'completedShipmentDetail' => ['shipmentRating' => ['actualRateType' => 'PAYOR_ACCOUNT_SHIPMENT', 'shipmentRateDetails' => [['rateType' => 'PAYOR_ACCOUNT_SHIPMENT', 'totalNetCharge' => 71.25, 'currency' => 'USD']]]]]]]],
            '/trackingnumbers' => function (Request $r) use (&$tracks) {
                return Http::response(['output' => ['completeTrackResults' => [['trackResults' => [$tracks]]]]]);
            },
            '/pickups' => ['output' => ['pickupConfirmationCode' => '3001']],
        ]);
        $this->assertSame('740561073', $this->use($account, fn ($a) => $a->check($account)));
        $this->assertSame([['service' => 'INTERNATIONAL_PRIORITY', 'name' => 'FedEx International Priority®', 'total' => '71.25', 'currency' => 'USD']], $this->use($account, fn ($a) => $a->rates($account, $this->abroad())));
        $booked = $this->use($account, fn ($a) => $a->book($account, $this->abroad(['service' => 'INTERNATIONAL_PRIORITY']), 'key-1'));
        $this->assertSame(['794953555571', ['amount' => '71.25', 'currency' => 'USD'], 2], [$booked['number'], $booked['price'], $this->pages($booked['label'])]);
        [$url, $body] = $this->last();
        $this->assertStringStartsWith('POST https://apis-sandbox.fedex.com/', $url);
        $customs = json_decode($body, true)['requestedShipment']['customsClearanceDetail'];
        $this->assertSame(['RECIPIENT', 52, 25], [$customs['dutiesPayment']['paymentType'], $customs['totalCustomsValue']['amount'], $customs['commodities'][1]['customsValue']['amount']]);
        $this->use($account, fn ($a) => $a->book($account, $this->home(['service' => 'FEDEX_GROUND']), 'key-2'));

        $seen = $this->use($account, fn ($a) => $a->track($account, '794953555571'));
        $this->assertSame([['transit', 'out_for_delivery', 'delivered'], 'S.KHAN'], [array_column($seen['events'], 'group'), $seen['events'][2]['recipient']]);
        array_splice($tracks['scanEvents'], 1, 0, [$scan('RS', 'Returning package to shipper', '2026-11-02T09:00:00+04:00')]);
        $this->assertSame('returned', $this->use($account, fn ($a) => $a->track($account, '794953555571'))['group'], 'Delivered to us again is not a delivery.');
        $tracks = ['error' => ['code' => 'TRACKING.TRACKINGNUMBER.NOTFOUND', 'message' => 'Tracking number cannot be found.']];
        $this->assertSame([], $this->use($account, fn ($a) => $a->track($account, '794953555571'))['events']);
        $this->assertSame('accepted', $this->use($account, fn ($a) => $a->cancel($account, '794953555571', 'Not needed', 'c-1')));
        $this->assertSame('PRN 3001', $this->use($account, fn ($a) => $a->pickup($account, $this->pickup('INTERNATIONAL_PRIORITY'), 'p-1')));
    }

    public function test_dhl(): void
    {
        $account = $this->account('dhl', ['credentials' => ['number' => '123456789', 'system' => 'live'] + self::SECRETS]);
        $this->answers([
            '/address-validate' => ['address' => []],
            '/rates' => ['products' => [['productName' => 'EXPRESS WORLDWIDE', 'productCode' => 'P', 'totalPrice' => [['currencyType' => 'PULCL', 'priceCurrency' => 'PKR', 'price' => 20000], ['currencyType' => 'BILLC', 'priceCurrency' => 'USD', 'price' => 70.5]]], ['productName' => 'ON REQUEST', 'productCode' => 'X', 'totalPrice' => [['currencyType' => 'BILLC', 'price' => 0]]]]],
            '/shipments/9356579890/tracking' => ['shipments' => [['events' => [
                ['date' => '2026-11-02', 'time' => '09:00:00', 'typeCode' => 'OK', 'description' => 'Delivered', 'serviceArea' => [['code' => 'DXB', 'description' => 'Dubai-AE']], 'signedBy' => 'KHAN'],
                ['date' => '2026-10-31', 'time' => '09:00:00', 'typeCode' => 'CD', 'description' => 'Clearance event'], ['date' => '2026-10-30', 'time' => '18:00:00', 'typeCode' => 'PU', 'description' => 'Shipment picked up'],
            ]]]],
            '/shipments/1/tracking' => fn () => Http::response(['detail' => 'No shipments found', 'status' => 404], 404),
            'POST https://express.api.dhl.com/mydhlapi/shipments' => ['shipmentTrackingNumber' => '9356579890', 'documents' => [['imageFormat' => 'PDF', 'content' => base64_encode('%PDF-1.4 label'), 'typeCode' => 'label']], 'shipmentCharges' => [['currencyType' => 'BILLC', 'priceCurrency' => 'USD', 'price' => 70.5]]],
            '/pickups' => ['dispatchConfirmationNumbers' => ['PRG201227000256']],
        ]);
        $this->assertSame('123456789', $this->use($account, fn ($a) => $a->check($account)));
        $this->assertSame([['service' => 'P', 'name' => 'Express Worldwide', 'total' => '70.5', 'currency' => 'USD']], $this->use($account, fn ($a) => $a->rates($account, $this->abroad())));
        $booked = $this->use($account, fn ($a) => $a->book($account, $this->abroad(['service' => 'P', 'customs' => ['incoterm' => 'DDP']]), '01KBOOKINGKEY0000000000000'));
        $this->assertSame(['number' => '9356579890', 'status' => 'booked', 'label' => '%PDF-1.4 label', 'price' => ['amount' => '70.5', 'currency' => 'USD']], $booked);
        $sent = json_decode($this->last()[1], true);
        $this->assertSame(['2026-11-02T14:00:00 GMT+05:00', [['serviceCode' => 'DD']], 52], [$sent['plannedShippingDateAndTime'], $sent['valueAddedServices'], $sent['content']['declaredValue']]);
        $this->assertSame(28, strlen(end($this->sent)->header('Message-Reference')[0]));
        $this->use($account, fn ($a) => $a->book($account, $this->home(['service' => 'N']), 'key-2'));

        $seen = $this->use($account, fn ($a) => $a->track($account, '9356579890'));
        $this->assertSame([['transit', 'held', 'delivered'], 'KHAN', 'Dubai-AE'], [array_column($seen['events'], 'group'), $seen['events'][2]['recipient'], $seen['events'][2]['place']]);
        $this->assertSame([], $this->use($account, fn ($a) => $a->track($account, '1'))['events']);
        $this->assertSame('PRG201227000256', $this->use($account, fn ($a) => $a->pickup($account, $this->pickup('P'), 'p-1')));
        $before = count($this->sent);
        $parcel = $this->abroad();
        unset($parcel['pieces'][1]['length']);
        $this->refuses($account, fn ($a) => $a->book($account, $parcel, 'key-3'), 'length, width and height', false);
        $this->assertCount($before, $this->sent, 'Not even asked.');
    }

    private function soap(string $inner, bool $errors = false): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><Answer xmlns="http://ws.aramex.net/ShippingAPI/v1/"><Notifications>'.($errors ? '<Notification><Code>ERR01</Code><Message>Invalid username or password</Message></Notification>' : '').'</Notifications><HasErrors>'.($errors ? 'true' : 'false')."</HasErrors>{$inner}</Answer></s:Body></s:Envelope>";
    }

    public function test_aramex(): void
    {
        $account = $this->account('aramex');
        $pdf = base64_encode('%PDF-1.4 label');
        $update = fn (string $words, string $at, string $code) => "<b:TrackingResult><b:WaybillNumber>4711</b:WaybillNumber><b:UpdateCode>{$code}</b:UpdateCode><b:UpdateDescription>{$words}</b:UpdateDescription><b:UpdateDateTime>{$at}</b:UpdateDateTime><b:UpdateLocation>Dubai</b:UpdateLocation><b:Comments/></b:TrackingResult>";
        $by = fn (array $answers) => fn (Request $r) => Http::response(collect($answers)->first(fn ($a, $action) => str_ends_with($r->header('SOAPAction')[0], $action)), 200, ['Content-Type' => 'text/xml']);
        $tracked = '<TrackingResults xmlns:a="http://schemas.microsoft.com/2003/10/Serialization/Arrays" xmlns:b="http://ws.aramex.net/ShippingAPI/v1/"><a:KeyValueOfstringArrayOfTrackingResultmFAkxlpY><a:Key>4711</a:Key><a:Value>'
            .$update('Delivered', '2026-11-02T10:00:00', 'SH005').$update('Out for Delivery', '2026-11-02T08:00:00', 'SH003').$update('Delivered to the wrong branch', '2026-11-01T08:00:00', 'SH999').$update('Received at Origin Facility.', '2026-10-31T08:00:00', 'SH047').'</a:Value></a:KeyValueOfstringArrayOfTrackingResultmFAkxlpY></TrackingResults>';
        $label = "<ShipmentLabel><LabelURL/><LabelFileContents>{$pdf}</LabelFileContents></ShipmentLabel>";
        $this->answers(['.svc' => $by([
            '/CalculateRate' => $this->soap('<TotalAmount><CurrencyCode>USD</CurrencyCode><Value>42.5</Value></TotalAmount>'), '/TrackShipments' => $this->soap($tracked), '/PrintLabel' => $this->soap($label),
            '/CreateShipments' => $this->soap("<Shipments><ProcessedShipment><ID>4711</ID><HasErrors>false</HasErrors><Notifications/>{$label}</ProcessedShipment></Shipments>"),
            '/CreatePickup' => $this->soap('<ProcessedPickup><ID>P-9</ID></ProcessedPickup>'),
        ])]);
        $this->assertSame('20016 LHE', $this->use($account, fn ($a) => $a->check($account)));
        $rates = $this->use($account, fn ($a) => $a->rates($account, $this->abroad()));
        $this->assertSame([['PPX', 'EPX', 'GPX'], '42.5', 'USD'], [array_column($rates, 'service'), $rates[0]['total'], $rates[0]['currency']]);
        $this->assertSame(['OND'], array_column($this->use($account, fn ($a) => $a->rates($account, $this->home())), 'service'));
        $booked = $this->use($account, fn ($a) => $a->book($account, $this->abroad(['service' => 'PPX', 'receiver' => ['name' => 'Sara & <Co>']]), 'key-1'));
        $this->assertSame(['number' => '4711', 'status' => 'booked', 'label' => '%PDF-1.4 label'], $booked);
        $this->use($account, fn ($a) => $a->book($account, $this->home(['service' => 'OND', 'cod_amount' => '900.00']), 'key-2'));
        [$url, $body] = $this->last();
        $this->assertSame('POST https://ws.dev.aramex.net/ShippingAPI.V2/Shipping/Service_1_0.svc', $url);
        $this->assertStringContainsString('<CashOnDeliveryAmount><CurrencyCode>PKR</CurrencyCode><Value>900.00</Value></CashOnDeliveryAmount><Services>CODS</Services>', $body);
        $this->assertSame('%PDF-1.4 label', $this->use($account, fn ($a) => $a->label($account, '4711')));
        $seen = $this->use($account, fn ($a) => $a->track($account, '4711'));
        $this->assertSame(['facility', null, 'out_for_delivery', 'delivered'], array_column($seen['events'], 'group'), 'Words that only look like a delivery are none.');
        $this->assertSame('P-9', $this->use($account, fn ($a) => $a->pickup($account, $this->pickup('PPX'), 'p-1')));

        $this->answers(['.svc' => $this->soap('', true)]);
        $this->refuses($account, fn ($a) => $a->check($account), 'Invalid username or password', false);
        $this->answers(['.svc' => $this->soap('<Shipments><ProcessedShipment><ID/><HasErrors>true</HasErrors><Notifications><Notification><Code>ERR52</Code><Message>City is not valid</Message></Notification></Notifications></ProcessedShipment></Shipments>')]);
        $this->refuses($account, fn ($a) => $a->book($account, $this->home(['service' => 'OND']), 'key-3'), 'City is not valid', false);
    }

    private function refuses(CarrierAccount $account, callable $do, string $words, bool $again): void
    {
        try {
            $this->use($account, $do);
            $this->fail('This should have been refused.');
        } catch (CarrierError $e) {
            $this->assertStringContainsString($words, $e->getMessage());
            $this->assertSame($again, $e->again);
        }
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            'ups' => ['ups', ['response' => ['errors' => [['code' => '120100', 'message' => 'Missing or invalid shipper number']]]], 'Missing or invalid shipper number'],
            'fedex' => ['fedex', ['errors' => [['code' => 'SHIPPER.POSTALCODE.INVALID', 'message' => 'The postal code is not valid.']]], 'The postal code is not valid.'],
            'dhl' => ['dhl', ['title' => 'Bad request', 'detail' => 'Multiple problems found', 'additionalDetails' => ['998: product not available']], 'Multiple problems found 998: product not available'],
            'aramex' => ['aramex', [], 'could not be read'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_no_an_outage_and_a_failed_sign_in_are_told_apart(string $carrier, array $answer, string $words): void
    {
        $account = $this->account($carrier);
        $book = fn ($a) => $a->book($account, $this->abroad(), 'key-1');
        $token = ['oauth/token' => ['access_token' => 'x', 'expires_in' => 3599]];
        $this->answers([...$token, '/' => fn () => Http::response($answer, $carrier === 'aramex' ? 200 : 400)]);
        $this->refuses($account, $book, $words, $carrier === 'aramex');
        $this->answers([...$token, '/' => fn () => Http::response('Down', 503)]);
        $this->refuses($account, $book, '503', true);

        if (in_array($carrier, ['ups', 'fedex'], true)) {
            $account->credentials = ['key' => 'changed'] + $account->credentials;
            $this->answers(['oauth/token' => fn () => Http::response('Down', 503)]);
            $this->refuses($account, $book, '503', false);
            $this->assertCount(1, $this->sent, 'Without a sign-in nothing is booked, so it is a clear no.');
        }
    }

    public function test_a_shipment_goes_to_ups_with_its_label_and_not_when_cash_is_due(): void
    {
        $t = $this->t;
        $branch = $this->branch($t, 'ISB', 'Islamabad');
        $this->in($t, fn () => $branch->update(['phone' => '+92 51 5550100']));
        $this->rates($t);
        $merchant = $this->merchant($t);
        $partner = $this->in($t, fn () => Partner::create(['kind' => 'delivery', 'code' => 'UPS', 'name' => 'UPS']));
        $this->signIn($t, $owner = $this->owner($t));
        $this->get($this->url($t, '/app/carriers/accounts'))->assertOk()->assertSee('DHL Express')->assertSee('Which system')->assertSee('not yet been tried');
        $this->post($this->url($t, '/app/carriers'), ['carrier' => 'ups', 'name' => 'Our UPS', ...self::SECRETS, 'system' => 'neither'])->assertSessionHasErrors('system');
        $this->answers(['oauth/token' => fn () => Http::response(['response' => ['errors' => [['code' => '10401', 'message' => 'ClientId is Invalid']]]], 401)]);
        $this->post($this->url($t, '/app/carriers'), ['carrier' => 'ups', 'name' => 'Our UPS', 'partner' => $partner->ulid, ...self::SECRETS])->assertSessionHas('error', fn ($e) => str_contains($e, 'ClientId is Invalid'));
        $account = $this->in($t, fn () => CarrierAccount::query()->sole());
        $this->answers(['oauth/token' => ['access_token' => 'x', 'expires_in' => 3599], '/ship' => ['ShipmentResponse' => ['ShipmentResults' => ['ShipmentIdentificationNumber' => '1Z9', 'PackageResults' => ['TrackingNumber' => '1Z9', 'ShippingLabel' => ['GraphicImage' => self::picture()]]]]]]);
        $this->post($this->url($t, "/app/carriers/{$account->ulid}/check"))->assertSessionHas('status');
        $this->post($this->url($t, "/app/carriers/{$account->ulid}/active"), ['active' => 1])->assertSessionHas('status');
        $this->in($t, fn () => $account->refresh());
        $this->get($this->url($t, '/app/carriers/accounts'))->assertSee('Test system');

        $cash = $this->ready($t, $branch, ['merchant' => $merchant->ulid, 'receiver' => ['city' => 'Karachi'], 'cod_amount' => '900']);
        $this->refused('does not collect money', $t, fn () => app(Handovers::class)->book($owner, $cash, $account, ['service' => '11']));
        $paid = $this->ready($t, $branch, ['merchant' => $merchant->ulid, 'receiver' => ['city' => 'Karachi'], 'cod_amount' => null]);
        $h = $this->in($t, fn () => app(Handovers::class)->book($owner, $paid, $account, ['service' => '11']));
        $this->assertSame(['booked', '1Z9', null], [$h->state, $h->number, $h->problem]);
        $this->assertNotNull($this->in($t, fn () => CarrierShipment::query()->sole()->label_file_id));
        $this->get($this->url($t, "/app/shipments/{$paid->ulid}"))->assertOk()->assertSee('Our UPS')->assertSee('Test system');
        $this->get($this->url($t, "/app/shipments/{$paid->ulid}/carrier/{$h->ulid}/label"))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }
}
