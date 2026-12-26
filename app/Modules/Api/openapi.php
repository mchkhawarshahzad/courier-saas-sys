<?php

use App\Modules\Api\Models\ApiKey;
use App\Modules\Customs\Http\CustomsController;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Messaging\Models\Happening;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Models\IntegrationOrder;

/*
 * The description of the API, as OpenAPI 3.1. ApiTest compares it with the routes and with real answers,
 * so a field that is missing here fails a test. $server is the address of the company.
 */
return static function (string $server, string $company): array {
    $ref = fn (string $name) => ['$ref' => "#/components/schemas/{$name}"];
    $text = fn (string $about = '', mixed $example = null) => array_filter(['type' => 'string', 'description' => $about, 'example' => $example]);
    $maybe = fn (string $about = '', mixed $example = null) => array_filter(['type' => ['string', 'null'], 'description' => $about, 'example' => $example]);
    $time = ['type' => 'string', 'format' => 'date-time', 'example' => '2026-06-15T09:30:00Z'];
    $noTime = ['type' => ['string', 'null'], 'format' => 'date-time'];
    $list = fn (array $of) => ['type' => 'array', 'items' => $of];
    $amount = ['type' => ['string', 'number'], 'description' => 'Up to four decimals. Text avoids rounding.', 'example' => '1500.00'];
    // Everything an answer contains is always there; what may be empty is null.
    $object = fn (array $properties, string $about = '') => array_filter(['type' => 'object', 'description' => $about, 'required' => array_keys($properties), 'additionalProperties' => false, 'properties' => $properties]);
    $input = fn (array $properties, array $required = []) => array_filter(['type' => 'object', 'required' => $required, 'additionalProperties' => false, 'properties' => $properties]);
    $one = fn (string $name) => $object(['data' => $ref($name)]);
    $many = fn (string $name) => $object(['data' => $list($ref($name))]);
    $paged = fn (string $name) => $object(['data' => $list($ref($name)), 'next_cursor' => $maybe('Send it as "cursor" to get the next page. Null on the last one.')]);
    $query = fn (string $name, array $schema, string $about = '') => array_filter(['name' => $name, 'in' => 'query', 'schema' => $schema, 'description' => $about]);
    $path = fn (string $name, string $about) => ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => $about];
    $pages = [$query('limit', ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25]), $query('cursor', ['type' => 'string'])];
    $range = [$query('from', ['type' => 'string'], 'A day or a moment. A day starts in the time zone of the company.'), $query('to', ['type' => 'string'], 'Up to, and without, this moment.')];
    $number = $path('number', 'Tracking number');
    $json = fn (array $schema) => ['application/json' => ['schema' => $schema]];
    $file = fn (string ...$types) => array_fill_keys($types, ['schema' => ['type' => 'string', 'format' => 'binary']]);

    $operation = function (string $tag, string $summary, ?string $scope, array $answers, array $more = []) use ($json, $ref) {
        $write = $more['idempotent'] ?? false;
        $responses = [];

        foreach ($answers as $status => $content) {
            $responses[(string) $status] = ['description' => $status === 202 ? 'Received; the company decides' : 'Done', 'content' => isset($content['type']) ? $json($content) : $content];
        }

        foreach ([401 => 'No valid key', 403 => 'The key lacks the scope, or the account is closed', 404 => 'Not found', 422 => 'Something in the request is wrong or not possible', 429 => 'Too many requests; see Retry-After'] + ($write ? [400 => 'No Idempotency-Key', 409 => 'The first request with this key is still running'] : []) as $status => $about) {
            $responses[(string) $status] = ['description' => $about, 'content' => $json($ref('Error'))];
        }

        return array_filter([
            'tags' => [$tag], 'summary' => $summary, 'description' => trim(($more['about'] ?? '').($scope ? "\n\nScope: `{$scope}`" : '')),
            'parameters' => [...($more['parameters'] ?? []), ...($write ? [['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'maxLength' => 100], 'description' => 'A new value, such as a UUID, for each new request; the same one when you repeat it. Answers are remembered for 24 hours.']] : [])],
            'requestBody' => isset($more['body']) ? ['required' => $more['needs'] ?? true, 'content' => $json($more['body'])] : null,
            'responses' => $responses, 'x-scope' => $scope,
        ]);
    };

    $contact = ['name' => $text('', 'Sana Malik'), 'company' => $maybe(), 'phone' => $text('', '+92 300 1234567'), 'email' => $maybe(), 'line1' => $text('', '12 Mall Road'), 'line2' => $maybe(), 'city' => $text('', 'Karachi'), 'state' => $maybe(), 'postal_code' => $maybe('', '74000'), 'country' => $text('Two letters, ISO 3166', 'PK')];
    $size = ['type' => ['string', 'number', 'null'], 'description' => 'Centimetres. Give all three or none.'];
    $charge = ['kind' => $text('', 'freight'), 'description' => $text('', 'Freight'), 'amount' => $text('', '350.0000'), 'currency' => $text('', 'PKR')];
    $status = ['status' => $text('Code of the status; companies can add their own', 'in_transit'), 'status_label' => $text('', 'In transit'), 'status_group' => $text('Fixed groups for programs: '.implode(', ', array_column(StatusCategory::cases(), 'value')), 'transit')];
    $newParcel = $input(['weight' => ['type' => ['string', 'number'], 'description' => 'Kilograms', 'example' => '1.2'], 'length' => $size, 'width' => $size, 'height' => $size, 'contents' => $maybe('', 'Books')], ['weight']);

    $declaration = [
        'incoterm' => ['type' => 'string', 'enum' => array_keys(CustomsDeclaration::INCOTERMS), 'description' => 'DDP: the sender pays duties; otherwise the receiver'], 'reason' => ['type' => 'string', 'enum' => array_keys(CustomsDeclaration::REASONS)], 'currency' => $text('', 'PKR'),
        'invoice_number' => $maybe(), 'invoice_date' => $maybe('Today when left out', '2026-06-16'), 'sender_tax_number' => $maybe(), 'receiver_tax_number' => $maybe(), 'note' => $maybe(),
        'items' => $list($input(['description' => $text('', 'Cotton T-shirts for men'), 'hs_code' => $text('6 to 10 digits', '610910'), 'origin' => $text('Country where it was made', 'PK'), 'quantity' => ['type' => 'integer', 'minimum' => 1], 'weight' => ['type' => ['string', 'number'], 'description' => 'Kilograms of the whole line without packing', 'example' => '1.2'], 'unit_value' => ['type' => ['string', 'number'], 'description' => 'Value of one', 'example' => '900']], ['description', 'hs_code', 'origin', 'quantity', 'weight', 'unit_value'])),
    ];

    return [
        'openapi' => '3.1.0',
        'info' => ['title' => "{$company} API", 'version' => '1.0.0', 'description' => 'Book and track shipments from your own program. Every request needs a key: `Authorization: Bearer ck_…`. Times are in UTC, amounts are text with four decimals. Within version 1 fields and addresses are only added, so ignore what you do not know.'],
        'servers' => [['url' => $server.'/api/v1']],
        'security' => [['key' => []]],
        'tags' => array_map(fn ($name) => ['name' => $name], ['Account', 'Shipments', 'Pickups', 'Prices', 'Money', 'Orders', 'Webhooks']),
        'paths' => [
            '/me' => ['get' => $operation('Account', 'Try your key', null, [200 => $one('Me')])],
            '/shipments' => [
                'get' => $operation('Shipments', 'List shipments', 'shipments.read', [200 => $paged('Shipment')], ['parameters' => [$query('status', ['type' => 'string']), $query('order_ref', ['type' => 'string'], 'Your own reference'), ...$range, ...$pages]]),
                'post' => $operation('Shipments', 'Book a shipment', 'shipments.write', [201 => $one('Shipment')], ['idempotent' => true, 'body' => $ref('NewShipment'), 'about' => 'Without `sender` and `address` the parcel is collected at your default place.']),
            ],
            '/shipments/bulk' => ['post' => $operation('Shipments', 'Book up to 100 shipments', 'shipments.write', [201 => $many('Shipment')], ['idempotent' => true, 'body' => $input(['shipments' => [...$list($ref('NewShipment')), 'minItems' => 1, 'maxItems' => 100]], ['shipments']), 'about' => 'Either all are booked or none. Errors name the place in the list, such as `shipments.3.receiver.city`.'])],
            '/shipments/{number}' => ['get' => $operation('Shipments', 'Show a shipment', 'shipments.read', [200 => $one('Shipment')], ['parameters' => [$number]])],
            '/shipments/{number}/tracking' => ['get' => $operation('Shipments', 'Track a shipment', 'shipments.read', [200 => $one('Tracking')], ['parameters' => [$number]])],
            '/shipments/{number}/cancel' => ['post' => $operation('Shipments', 'Ask to cancel a shipment', 'shipments.write', [202 => $one('Request')], ['idempotent' => true, 'parameters' => [$number], 'body' => $input(['reason' => $maybe()]), 'needs' => false, 'about' => 'Possible until the parcel has been collected. Read the answer under /requests/{id}.'])],
            '/shipments/{number}/label' => ['get' => $operation('Shipments', 'Get the label', 'shipments.read', [200 => $file('application/pdf', 'text/html')], ['parameters' => [$number, $query('format', ['type' => 'string', 'enum' => ['pdf', 'html'], 'default' => 'pdf'])], 'about' => '100 × 150 mm, one page for each piece. Use `html` and print it from a browser when names are in Arabic script.'])],
            '/shipments/{number}/proof' => ['get' => $operation('Shipments', 'Proof of delivery', 'shipments.read', [200 => $one('Proof')], ['parameters' => [$number]])],
            '/shipments/{number}/proof/{file}' => ['get' => $operation('Shipments', 'Download a proof', 'shipments.read', [200 => $file('application/pdf', 'image/png', 'image/jpeg')], ['parameters' => [$number, [...$path('file', 'Which one'), 'schema' => ['type' => 'string', 'enum' => ['pdf', 'signature', 'photo']]]]])],
            '/shipments/{number}/customs' => [
                'get' => $operation('Shipments', 'Show the customs declaration', 'shipments.read', [200 => $one('Customs')], ['parameters' => [$number], 'about' => 'Only for shipments to another country. `missing` names what the parcel needs before it may leave.']),
                'put' => $operation('Shipments', 'Declare the goods', 'shipments.write', [200 => $one('Customs')], ['parameters' => [$number], 'body' => $ref('NewCustoms'), 'about' => 'Replaces the declaration as a whole. Possible until the parcel has left the first branch.']),
            ],
            '/shipments/{number}/customs/{paper}' => ['get' => $operation('Shipments', 'Download a paper for customs', 'shipments.read', [200 => $file('application/pdf')], ['parameters' => [$number, [...$path('paper', 'Which one'), 'schema' => ['type' => 'string', 'enum' => CustomsController::PAPERS]]]])],
            '/addresses' => ['get' => $operation('Pickups', 'Places where we collect from you', 'requests.write', [200 => $many('Address')])],
            '/pickups' => ['post' => $operation('Pickups', 'Ask for a pickup', 'requests.write', [201 => $one('Request')], ['idempotent' => true, 'needs' => false, 'body' => $input([
                'address' => $maybe('Id of one of your places; the default one when left out'), 'date' => $maybe('', '2026-06-16'), 'window' => ['type' => ['string', 'null'], 'enum' => [...Shipment::PICKUP_WINDOWS, null]],
                'parcels' => ['type' => ['integer', 'null'], 'minimum' => 1], 'shipments' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'maxItems' => 200, 'description' => 'Tracking numbers'], 'note' => $maybe(),
            ])])],
            '/requests/{id}' => ['get' => $operation('Pickups', 'Show a request', 'requests.write', [200 => $one('Request')], ['parameters' => [$path('id', 'Id of the request')]])],
            '/rates' => ['post' => $operation('Prices', 'Calculate prices', 'rates.read', [200 => $many('Rate')], ['body' => $input([
                'service' => $maybe('Code; without it all services for the route are priced', 'STD'), 'sender' => $ref('Place'), 'receiver' => $ref('Place'), 'pieces' => [...$list($newParcel), 'minItems' => 1], 'cod_amount' => $amount, 'declared_value' => $amount, 'insured' => ['type' => 'boolean'], 'promo_code' => $maybe(),
            ], ['sender', 'receiver', 'pieces'])])],
            '/services' => ['get' => $operation('Prices', 'Services', 'rates.read', [200 => $many('Service')])],
            '/branches' => ['get' => $operation('Prices', 'Branches', 'rates.read', [200 => $many('Branch')], ['parameters' => [$query('city', ['type' => 'string'])]])],
            '/cod-collections' => ['get' => $operation('Money', 'Cash collected for you', 'finance.read', [200 => $paged('Collection')], ['parameters' => [...$range, $query('settled', ['type' => 'boolean'], 'Whether it is part of a settlement'), ...$pages]])],
            '/statement' => ['get' => $operation('Money', 'Statement of your account', 'finance.read', [200 => $one('Statement')], ['parameters' => [$query('currency', ['type' => 'string']), $query('from', ['type' => 'string', 'format' => 'date']), $query('to', ['type' => 'string', 'format' => 'date'])], 'about' => 'The last 30 days, unless you name others. Above zero we owe you.'])],
            '/settlements' => ['get' => $operation('Money', 'List settlements', 'finance.read', [200 => $paged('Settlement')], ['parameters' => $pages])],
            '/settlements/{id}' => ['get' => $operation('Money', 'Show a settlement', 'finance.read', [200 => $one('SettlementWithItems')], ['parameters' => [$path('id', 'Id of the settlement')]])],
            '/invoices' => ['get' => $operation('Money', 'List invoices and notes', 'finance.read', [200 => $paged('Invoice')], ['parameters' => $pages])],
            '/invoices/{id}' => ['get' => $operation('Money', 'Show an invoice', 'finance.read', [200 => $one('InvoiceWithItems')], ['parameters' => [$path('id', 'Id of the invoice')]])],
            '/invoices/{id}/pdf' => ['get' => $operation('Money', 'Download an invoice', 'finance.read', [200 => $file('application/pdf')], ['parameters' => [$path('id', 'Id of the invoice')]])],
            '/orders' => ['post' => $operation('Orders', 'Send an order of your shop', 'orders.write', [201 => $one('Order')], ['idempotent' => true, 'body' => $input([
                'shop' => $maybe('Id of the shop in the portal; needed when you have several of your own'), 'id' => $text('Your id of the order. The same id is the same order, however often it comes', '1001'), 'number' => $text('What people see', 'ORDER-1001'),
                'receiver' => $ref('NewContact'), 'items' => $list($input(['name' => $text('', 'Blue cup'), 'quantity' => ['type' => 'integer', 'minimum' => 1]], ['name', 'quantity'])), 'weight' => [...$amount, 'description' => 'Kilograms. Left out, the usual weight of the shop is used'],
                'cod_amount' => [...$amount, 'description' => 'To collect at the door. Nothing means it is paid'], 'currency' => $maybe('Your own when left out', 'PKR'), 'service' => $maybe('The usual one of the shop when left out'), 'note' => $maybe('For the rider'),
            ], ['id', 'receiver']), 'about' => 'Unlike a shipment, an order never fails because something is missing: it waits in the portal with the reason, where a person can put it right. With automatic booking it has a shipment moments later; a webhook tells you, or ask for the order.'])],
            '/orders/{id}' => ['get' => $operation('Orders', 'Show an order', 'orders.write', [200 => $one('Order')], ['parameters' => [$path('id', 'Id from the answer to the order')]])],
            '/orders/{id}/cancel' => ['post' => $operation('Orders', 'Cancel an order', 'orders.write', [200 => $one('Order')], ['idempotent' => true, 'needs' => false, 'body' => $input([]), 'parameters' => [$path('id', 'Id from the answer to the order')], 'about' => 'If it is booked already, we ask the company to cancel the shipment.'])],
            '/webhooks' => [
                'get' => $operation('Webhooks', 'List webhooks', 'webhooks.manage', [200 => $many('Webhook')]),
                'post' => $operation('Webhooks', 'Add a webhook', 'webhooks.manage', [201 => $one('NewWebhook')], ['idempotent' => true, 'body' => $input(['url' => $text('Starts with https://', 'https://shop.example/courier'), 'events' => $list(['type' => 'string', 'enum' => array_keys(Happening::KINDS)])], ['url', 'events']), 'about' => 'The secret to check signatures with is only in this answer.']),
            ],
            '/webhooks/{id}' => ['delete' => $operation('Webhooks', 'Remove a webhook', 'webhooks.manage', [200 => $one('Webhook')], ['parameters' => [$path('id', 'Id of the webhook')]])],
        ],
        'webhooks' => array_combine(array_keys(Happening::KINDS), array_map(fn ($about, $kind) => ['post' => ['summary' => $about, 'operationId' => $kind, 'requestBody' => ['content' => $json($ref('Event'))], 'responses' => ['200' => ['description' => 'Any 2xx answer within 10 seconds means received']]]], Happening::KINDS, array_keys(Happening::KINDS))),
        'components' => [
            'securitySchemes' => ['key' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Made in the merchant portal under API. Scopes: '.implode(', ', array_keys(ApiKey::SCOPES))]],
            'schemas' => [
                'Order' => $object(['id' => $text(), 'order_id' => $text('Your id', '1001'), 'number' => $text('', 'ORDER-1001'), 'state' => ['type' => 'string', 'enum' => array_keys(IntegrationOrder::STATES)], 'reason' => $maybe('Why it is not booked'), 'shipment' => $maybe('Tracking number', 'TRK2600001372')]),
                'Webhook' => $object($webhook = ['id' => $text(), 'url' => $text(), 'events' => $list(['type' => 'string']), 'is_active' => ['type' => 'boolean'], 'failing_since' => $noTime]),
                'NewWebhook' => $object([...$webhook, 'secret' => $text('', 'whsec_…')]),
                'Event' => $object(['id' => $text('The same when an event is sent again'), 'type' => ['type' => 'string', 'enum' => [...array_keys(Happening::KINDS), 'ping']], 'created_at' => $time, 'data' => ['type' => 'object', 'description' => 'For shipments: number, order_ref, status, status_label, status_group, at, city, cash_on_delivery. Otherwise the same fields as the request, settlement or invoice has in this API; a payment has number, received_on, method, amount.']]),
                'Error' => $object(['code' => $text('For programs; does not change', 'invalid'), 'message' => $text('For people'), 'errors' => ['type' => 'object', 'description' => 'Field => messages', 'additionalProperties' => $list(['type' => 'string'])], 'request_id' => $text('Name it when you ask for help')]),
                'Money' => $object(['amount' => $text('', '1500.0000'), 'currency' => $text('', 'PKR')]),
                'Contact' => $object($contact),
                'NewContact' => $input($contact, ['name', 'phone', 'line1', 'city']),
                'Place' => $input(['city' => $text('', 'Lahore'), 'postal_code' => $maybe(), 'country' => $maybe('The country of the company when left out', 'PK')], ['city']),
                'NewCustoms' => $input($declaration, ['incoterm', 'reason', 'currency', 'items']),
                'Customs' => $object([
                    'missing' => $list(['type' => 'string']), 'declaration' => ['anyOf' => [$object([...$declaration, 'total' => $ref('Money')]), ['type' => 'null']]],
                    'estimate' => ['description' => 'Only an estimate; customs decides', 'anyOf' => [$object(['duty' => $ref('Money'), 'tax' => $ref('Money'), 'payer' => ['type' => 'string', 'enum' => ['sender', 'receiver']], 'without_rate' => $list(['type' => 'string'])]), ['type' => 'null']]],
                ]),
                'NewShipment' => $input([
                    'order_ref' => $maybe('Your own reference', 'ORDER-1001'), 'service' => $text('Code from /services', 'STD'), 'address' => $maybe('Id from /addresses, instead of `sender`'), 'sender' => $ref('NewContact'), 'receiver' => $ref('NewContact'),
                    'pieces' => [...$list($newParcel), 'minItems' => 1, 'maxItems' => 200], 'payment_method' => ['type' => ['string', 'null'], 'enum' => [...array_keys(Shipment::PAYMENT), null], 'description' => 'Your account when you have one, otherwise the sender pays'],
                    'cod_amount' => $amount, 'declared_value' => $amount, 'insured' => ['type' => 'boolean'], 'promo_code' => $maybe(), 'instructions' => $maybe('For the rider'), 'pickup_date' => $maybe('', '2026-06-16'), 'pickup_window' => ['type' => ['string', 'null'], 'enum' => [...Shipment::PICKUP_WINDOWS, null]],
                    'customs' => ['description' => 'For another country; can also be sent later', ...$ref('NewCustoms')],
                ], ['service', 'receiver', 'pieces']),
                'Me' => $object(['merchant' => $object(['code' => $text(), 'name' => $text()]), 'key' => $object(['name' => $text(), 'scopes' => $list(['type' => 'string']), 'expires_at' => $noTime])]),
                'Shipment' => $object([
                    'number' => $text('Tracking number', 'TRK2600001372'), 'airway_bill' => $text(), 'order_ref' => $maybe(), 'source' => $text('', 'api'), 'service' => $text('', 'STD'), ...$status, 'status_changed_at' => $time, 'created_at' => $time, 'expected_delivery_at' => $noTime, 'delivered_at' => $noTime,
                    'sender' => $ref('Contact'), 'receiver' => $ref('Contact'), 'pieces' => $list($object(['barcode' => $text(), 'weight' => $text('', '1.200'), 'length' => $maybe(), 'width' => $maybe(), 'height' => $maybe(), 'contents' => $maybe()])),
                    'weight' => $object(['actual' => $text(), 'volumetric' => $text(), 'chargeable' => $text()]), 'payment_method' => ['type' => 'string', 'enum' => array_keys(Shipment::PAYMENT)], 'cash_on_delivery' => $ref('Money'), 'declared_value' => $ref('Money'),
                    'charges' => $list($object($charge)), 'total' => $ref('Money'), 'tracking_url' => $text(),
                ]),
                'Tracking' => $object(['number' => $text(), ...$status, 'expected_delivery_at' => $noTime, 'delivered_at' => $noTime, 'events' => $list($object([...$status, 'at' => $time, 'city' => $maybe()])), 'movements' => $list($object(['at' => $time, 'text' => $text('In the words of the carrier'), 'place' => $maybe()]))]),
                'Proof' => $object(['delivered_at' => $time, 'recipient' => $text(), 'relation' => $maybe(), 'code_checked' => ['type' => 'boolean'], 'note' => $maybe(), 'latitude' => $maybe(), 'longitude' => $maybe(), 'files' => $object(['pdf' => $text(), 'signature' => $maybe(), 'photo' => $maybe()], 'Addresses to download them, with the same key')]),
                'Address' => $object(['id' => $text(), 'label' => $text(), 'is_default' => ['type' => 'boolean'], ...$contact]),
                'Request' => $object(['id' => $text(), 'kind' => ['type' => 'string', 'enum' => ['pickup', 'cancellation', 'return']], 'status' => ['type' => 'string', 'enum' => ['open', 'accepted', 'done', 'declined', 'withdrawn']], 'shipments' => $list(['type' => 'string']), 'address' => $maybe(), 'date' => $maybe(), 'window' => $maybe(), 'parcels' => ['type' => ['integer', 'null']], 'reason' => $maybe(), 'reply' => $maybe(), 'created_at' => $time]),
                'Rate' => $object(['service' => $text(), 'name' => $text(), 'transit_hours' => ['type' => 'integer'], 'chargeable_weight' => $text(), 'charges' => $list($object($charge)), 'total' => $ref('Money')]),
                'Service' => $object(['code' => $text(), 'name' => $text(), 'scope' => $text(), 'transit_hours' => ['type' => 'integer']]),
                'Branch' => $object(['code' => $text(), 'name' => $text(), 'phone' => $maybe(), 'line1' => $text(), 'line2' => $maybe(), 'city' => $text(), 'state' => $maybe(), 'postal_code' => $maybe(), 'country' => $text(), 'latitude' => $maybe(), 'longitude' => $maybe(), 'opening_hours' => ['type' => ['object', 'null'], 'description' => 'Weekday => [open, close], or null when closed', 'additionalProperties' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']]]]),
                'Collection' => $object(['id' => $text(), 'shipment' => $text(), 'order_ref' => $maybe(), 'collected_at' => $time, 'cash_on_delivery' => $ref('Money'), 'state' => ['type' => 'string', 'enum' => ['rider', 'handed', 'branch', 'transit', 'reconciled']], 'settlement' => $maybe('Number of the settlement')]),
                'Statement' => $object(['from' => $text(), 'to' => $text(), 'opening' => $ref('Money'), 'closing' => $ref('Money'), 'entries' => $list($object(['date' => $text(), 'text' => $text(), 'reference' => $text(), 'amount' => $ref('Money'), 'balance' => $ref('Money')]))]),
                'Settlement' => $object($settlement = ['id' => $text(), 'number' => $text(), 'state' => ['type' => 'string', 'enum' => ['approved', 'part_paid', 'completed']], 'approved_at' => $noTime, 'completed_at' => $noTime, 'collected' => $ref('Money'), 'deductions' => $ref('Money'), 'net' => $ref('Money'), 'paid' => $ref('Money')]),
                'SettlementWithItems' => $object([...$settlement, 'items' => $list($object(['kind' => $text(), 'reference' => $maybe(), 'description' => $text(), 'amount' => $text(), 'currency' => $text()]))]),
                'Invoice' => $object($invoice = ['id' => $text(), 'number' => $text(), 'kind' => ['type' => 'string', 'enum' => ['invoice', 'credit_note', 'debit_note']], 'issued_on' => $text(), 'due_on' => $maybe(), 'net' => $ref('Money'), 'tax' => $ref('Money'), 'total' => $ref('Money'), 'settled' => $ref('Money')]),
                'InvoiceWithItems' => $object([...$invoice, 'items' => $list($object(['description' => $text(), 'shipment' => $maybe(), 'amount' => $text(), 'currency' => $text()]))]),
            ],
        ],
    ];
};
