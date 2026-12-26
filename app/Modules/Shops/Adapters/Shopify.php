<?php

namespace App\Modules\Shops\Adapters;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\ShopAdapter;
use App\Modules\Shops\ShopError;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The GraphQL Admin API of Shopify. The merchant makes an app for the own store in Shopify's Dev Dashboard; with its
 * id and secret we get a token that lasts a day (client credentials grant).
 */
class Shopify extends ShopAdapter
{
    public const LABEL = 'Shopify';

    public const FIELDS = ['client_id' => ['Client ID', false, true], 'client_secret' => ['Client secret', true, true]];

    public const DEFAULTS = ['statuses' => 'unfulfilled', 'cod' => 'Cash on Delivery (COD)'];

    public const STEPS = ['Make an app in the Dev Dashboard of Shopify, in the same organization as your store.', 'Give it the scopes read_orders, write_orders, read_merchant_managed_fulfillment_orders, write_merchant_managed_fulfillment_orders and access to customer names, addresses and phone numbers.', 'Install it in your store and copy its Client ID and Client secret here.', 'The address is the one that ends in myshopify.com.'];

    public const ORDER = <<<'GQL'
        fragment CourierOrder on Order { id name createdAt cancelledAt currencyCode displayFinancialStatus displayFulfillmentStatus paymentGatewayNames email phone note currentTotalWeight
          currentTotalPriceSet { shopMoney { amount } } totalOutstandingSet { shopMoney { amount } }
          shippingAddress { name company phone address1 address2 city province zip countryCodeV2 }
          lineItems(first: 50) { nodes { name currentQuantity } } }
        GQL;

    public const SHOP = 'query CourierShop { shop { name myshopifyDomain } }';

    public const ORDERS = 'query CourierOrders($query: String!, $after: String) { orders(first: 25, after: $after, query: $query, sortKey: UPDATED_AT) { nodes { ...CourierOrder } pageInfo { hasNextPage endCursor } } } '.self::ORDER;

    public const ONE = 'query CourierOne($id: ID!) { order(id: $id) { ...CourierOrder } } '.self::ORDER;

    public const HOOK = 'mutation CourierHook($topic: WebhookSubscriptionTopic!, $input: WebhookSubscriptionInput!) { webhookSubscriptionCreate(topic: $topic, webhookSubscription: $input) { webhookSubscription { id } userErrors { field message } } }';

    public const UNHOOK = 'mutation CourierUnhook($id: ID!) { webhookSubscriptionDelete(id: $id) { deletedWebhookSubscriptionId userErrors { field message } } }';

    public const OPEN = 'query CourierOpen($id: ID!) { order(id: $id) { canMarkAsPaid fulfillmentOrders(first: 20) { nodes { id status } } fulfillments(first: 20) { id trackingInfo { number } } } }';

    public const FULFIL = 'mutation CourierFulfil($input: FulfillmentInput!) { fulfillmentCreate(fulfillment: $input) { fulfillment { id } userErrors { field message } } }';

    public const EVENT = 'mutation CourierEvent($input: FulfillmentEventInput!) { fulfillmentEventCreate(fulfillmentEvent: $input) { fulfillmentEvent { id } userErrors { field message } } }';

    public const PAID = 'mutation CourierPaid($input: OrderMarkAsPaidInput!) { orderMarkAsPaid(input: $input) { order { id } userErrors { field message } } }';

    public const TAG = 'mutation CourierTag($id: ID!, $tags: [String!]!) { tagsAdd(id: $id, tags: $tags) { userErrors { field message } } }';

    public function check(Integration $shop): string
    {
        if (! preg_match('#^https://[a-z0-9][a-z0-9-]*\.myshopify\.com$#', $this->base($shop))) {
            throw new DomainRuleViolation(__('Enter the address that ends in .myshopify.com. You find it under Settings, Domains in Shopify.'));
        }

        return (string) $this->ask($shop, self::SHOP)['shop']['name'];
    }

    public function connect(Integration $shop): void
    {
        $known = $shop->credentials['hooks'] ?? [];

        foreach (['ORDERS_CREATE', 'ORDERS_UPDATED'] as $topic) {
            $known[$topic] ??= $this->change($shop, self::HOOK, ['topic' => $topic, 'input' => ['uri' => $shop->hookUrl(), 'format' => 'JSON']], 'webhookSubscriptionCreate')['webhookSubscription']['id'];
            $shop->update(['credentials' => [...$shop->credentials, 'hooks' => $known]]);
        }
    }

    public function disconnect(Integration $shop): void
    {
        foreach ($shop->credentials['hooks'] ?? [] as $id) {
            $this->ask($shop, self::UNHOOK, ['id' => $id]);
        }

        Cache::forget($this->tokenKey($shop));
    }

    public function orders(Integration $shop, Carbon $since): iterable
    {
        $after = null;

        do {
            $page = $this->ask($shop, self::ORDERS, ['query' => "updated_at:>='{$since->utc()->format('Y-m-d\TH:i:s\Z')}'", 'after' => $after])['orders'];

            foreach ($page['nodes'] as $o) {
                yield $this->read($shop, $o);
            }

            $after = $page['pageInfo']['hasNextPage'] ? $page['pageInfo']['endCursor'] : null;
        } while ($after !== null);
    }

    public function order(Integration $shop, string $id): ?array
    {
        $o = $this->ask($shop, self::ONE, ['id' => $id])['order'] ?? null;

        return $o === null ? null : $this->read($shop, $o);
    }

    public function webhook(Integration $shop, Request $request): ?string
    {
        $secret = (string) ($shop->credentials['client_secret'] ?? '');

        if ($secret === '' || ! hash_equals(base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true)), (string) $request->header('X-Shopify-Hmac-Sha256'))) {
            throw new ShopError('The signature is wrong.');
        }

        return is_string($id = $request->json('admin_graphql_api_id')) && str_starts_with($id, 'gid://shopify/Order/') ? $id : null;
    }

    public function shipped(Integration $shop, IntegrationOrder $order, Shipment $shipment): void
    {
        $t = $this->tracking($shop, $shipment);
        $now = $this->ask($shop, self::OPEN, ['id' => $order->external_id])['order'];
        $open = self::rows($now['fulfillmentOrders']['nodes'])->whereIn('status', ['OPEN', 'IN_PROGRESS']);

        // Nothing left to fulfil: it was done by hand, or our own call came through and only its answer got lost.
        if ($open->isNotEmpty()) {
            $this->change($shop, self::FULFIL, ['input' => ['lineItemsByFulfillmentOrder' => $open->map(fn ($f) => ['fulfillmentOrderId' => $f['id']])->values()->all(), 'trackingInfo' => $t, 'notifyCustomer' => true]], 'fulfillmentCreate');
        }
    }

    public function finished(Integration $shop, IntegrationOrder $order, Shipment $shipment, string $result): void
    {
        $now = $this->ask($shop, self::OPEN, ['id' => $order->external_id])['order'];
        $ours = self::rows($now['fulfillments'])->first(fn ($f) => self::rows($f['trackingInfo'])->contains('number', $shipment->tracking_no));

        if ($result === 'delivered' && $ours) {
            $this->change($shop, self::EVENT, ['input' => ['fulfillmentId' => $ours['id'], 'status' => 'DELIVERED']], 'fulfillmentEventCreate');
        }

        if ($result === 'delivered' && $now['canMarkAsPaid'] && $this->collects($shop, $order)) {
            $this->change($shop, self::PAID, ['input' => ['id' => $order->external_id]], 'orderMarkAsPaid');
        }

        $this->change($shop, self::TAG, ['id' => $order->external_id, 'tags' => ["courier-{$result}"]], 'tagsAdd');
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function ask(Integration $shop, string $query, array $variables = []): array
    {
        preg_match('/^(\w+ \w+)/', $query, $name);
        $url = $this->base($shop).'/admin/api/'.config('services.shopify.version').'/graphql.json';
        $answer = $this->json($this->call($shop, $name[1], $url, fn ($http) => $http->withHeaders(['X-Shopify-Access-Token' => $this->token($shop)])->post($url, ['query' => $query, 'variables' => (object) $variables])));

        // Errors come with status 200 here.
        if (! empty($answer['errors'])) {
            $busy = self::rows($answer['errors'])->contains(fn ($e) => ($e['extensions']['code'] ?? '') === 'THROTTLED');
            throw new ShopError('Shopify: '.mb_substr(implode(' ', array_column($answer['errors'], 'message')), 0, 300), $busy);
        }

        return $answer['data'];
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function change(Integration $shop, string $mutation, array $variables, string $field): array
    {
        $done = $this->ask($shop, $mutation, $variables)[$field];

        if (! empty($done['userErrors'])) {
            $error = 'Shopify: '.implode(' ', array_column($done['userErrors'], 'message'));
            $shop->log('out', $field, false, $error);
            throw new ShopError(mb_substr($error, 0, 300));
        }

        return $done;
    }

    private function token(Integration $shop): string
    {
        // Encrypted, because a cache is not a safe.
        $kept = Cache::get($this->tokenKey($shop));

        if (is_string($kept)) {
            return decrypt($kept);
        }

        $url = $this->base($shop).'/admin/oauth/access_token';
        $answer = $this->json($this->call($shop, 'New access token', $url, fn ($http) => $http->asForm()->post($url, ['grant_type' => 'client_credentials', 'client_id' => $shop->credentials['client_id'], 'client_secret' => $shop->credentials['client_secret']])));
        $token = (string) ($answer['access_token'] ?? throw new ShopError('Shopify gave no access token.'));
        Cache::put($this->tokenKey($shop), encrypt($token), max(60, (int) ($answer['expires_in'] ?? 3600) - 600));

        return $token;
    }

    /** New credentials get a new token. */
    private function tokenKey(Integration $shop): string
    {
        return 'shopify-token:'.hash('sha256', $shop->tenant_id.'|'.$shop->store_url.'|'.$shop->credentials['client_id'].'|'.$shop->credentials['client_secret']);
    }

    /**
     * @param  array<string, mixed>  $o
     * @return array<string, mixed>
     */
    private function read(Integration $shop, array $o): array
    {
        $to = $o['shippingAddress'] ?? [];
        $methods = $o['paymentGatewayNames'] ?? [];
        $due = self::amount($o['totalOutstandingSet']['shopMoney']['amount'] ?? 0);

        return [
            'external_id' => $o['id'], 'number' => $o['name'], 'status' => strtolower($o['displayFulfillmentStatus']), 'ordered_at' => $o['createdAt'], 'currency' => $o['currencyCode'],
            'total' => self::amount($o['currentTotalPriceSet']['shopMoney']['amount'] ?? 0), 'due' => $due, 'method' => self::rows($methods)->first(fn ($m) => strcasecmp($m, $shop->setting('cod')) === 0) ?? ($methods[0] ?? ''), 'paid' => (float) $due <= 0,
            'cancelled' => $o['cancelledAt'] !== null, 'weight' => self::kilos((float) $o['currentTotalWeight'] / 1000), 'note' => $o['note'] ?: null,
            'items' => self::rows($o['lineItems']['nodes'])->where('currentQuantity', '>', 0)->map(fn ($l) => ['name' => $l['name'], 'quantity' => (int) $l['currentQuantity']])->values()->all(),
            'receiver' => [
                'name' => $to['name'] ?? null, 'company' => $to['company'] ?? null, 'phone' => ($to['phone'] ?? null) ?: ($o['phone'] ?? null), 'email' => $o['email'] ?? null, 'line1' => $to['address1'] ?? null, 'line2' => $to['address2'] ?? null,
                'city' => $to['city'] ?? null, 'state' => $to['province'] ?? null, 'postal_code' => $to['zip'] ?? null, 'country' => $to['countryCodeV2'] ?? null,
            ],
        ];
    }
}
