<?php

namespace App\Modules\Shops\Adapters;

use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\ShopAdapter;
use App\Modules\Shops\ShopError;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

/**
 * The REST API of Magento 2 and Adobe Commerce, signed with OAuth 1.0a: since 2.4.4 the token alone is refused
 * unless the shop loosens its settings. Magento has no webhooks of its own, so we ask every few minutes.
 */
class Magento extends ShopAdapter
{
    public const LABEL = 'Magento / Adobe Commerce';

    public const FIELDS = ['consumer_key' => ['Consumer Key', false, true], 'consumer_secret' => ['Consumer Secret', true, true], 'token' => ['Access Token', false, true], 'token_secret' => ['Access Token Secret', true, true]];

    public const DEFAULTS = ['statuses' => 'pending,processing', 'cod' => 'cashondelivery'];

    public const STEPS = ['Open System, Extensions, Integrations in the Magento admin and add an integration.', 'Under API give it Sales and Stores.', 'Save, activate, and copy the four values here.'];

    public function check(Integration $shop): string
    {
        $stores = $this->json($this->rest($shop, 'GET', 'store/storeConfigs'));
        $this->rest($shop, 'GET', 'orders', $this->search(now()->addYear(), 1, 1));
        $shop->settings = [...$shop->settings, 'weight_unit' => $stores[0]['weight_unit'] ?? 'kgs'];

        return (string) parse_url($this->base($shop), PHP_URL_HOST);
    }

    public function orders(Integration $shop, Carbon $since): iterable
    {
        for ($page = 1; $page <= 100; $page++) {
            $found = $this->json($this->rest($shop, 'GET', 'orders', $this->search($since, $page, 50)));

            foreach ($found['items'] ?? [] as $o) {
                yield $this->read($shop, $o);
            }

            // Beyond the end Magento gives the last page again.
            if ($page * 50 >= (int) ($found['total_count'] ?? 0)) {
                return;
            }
        }
    }

    public function order(Integration $shop, string $id): ?array
    {
        return $this->read($shop, $this->json($this->rest($shop, 'GET', 'orders/'.(int) $id)));
    }

    public function shipped(Integration $shop, IntegrationOrder $order, Shipment $shipment): void
    {
        $t = $this->tracking($shop, $shipment);
        $now = $this->json($this->rest($shop, 'GET', 'shipments', ['searchCriteria' => ['filter_groups' => [['filters' => [['field' => 'order_id', 'value' => $order->external_id, 'condition_type' => 'eq']]]]]]));
        $told = self::rows($now['items'] ?? [])->flatMap(fn ($s) => array_column($s['tracks'] ?? [], 'track_number'))->contains($t['number']);

        if (! $told) {
            $this->rest($shop, 'POST', "order/{$order->external_id}/ship", ['notify' => true, 'tracks' => [['track_number' => $t['number'], 'title' => $t['company'], 'carrier_code' => 'custom']]]);
        }
    }

    public function finished(Integration $shop, IntegrationOrder $order, Shipment $shipment, string $result): void
    {
        $now = $this->json($this->rest($shop, 'GET', "orders/{$order->external_id}"));

        // The invoice is what marks an order as paid.
        if ($result === 'delivered' && $this->collects($shop, $order) && (float) ($now['total_due'] ?? 0) > 0) {
            $this->rest($shop, 'POST', "order/{$order->external_id}/invoice", ['capture' => true, 'notify' => false]);
            $now = $this->json($this->rest($shop, 'GET', "orders/{$order->external_id}"));
        }

        $this->rest($shop, 'POST', "orders/{$order->external_id}/comments", ['statusHistory' => ['comment' => "{$shipment->tracking_no} ".($result === 'delivered' ? 'was delivered.' : 'came back.'), 'status' => $now['status'], 'parent_id' => (int) $order->external_id, 'is_customer_notified' => 0, 'is_visible_on_front' => 0]]);
    }

    /** @return array<string, mixed> */
    private function search(Carbon $since, int $page, int $size): array
    {
        return ['searchCriteria' => [
            'filter_groups' => [['filters' => [['field' => 'updated_at', 'value' => $since->utc()->format('Y-m-d H:i:s'), 'condition_type' => 'gteq']]]],
            'sortOrders' => [['field' => 'entity_id', 'direction' => 'ASC']], 'pageSize' => $size, 'currentPage' => $page,
        ]];
    }

    /** @param  array<string, mixed>  $data */
    private function rest(Integration $shop, string $method, string $path, array $data = []): Response
    {
        $url = $this->base($shop)."/rest/V1/{$path}";
        $query = $method === 'GET' ? $data : [];
        $header = self::authorization($method, $url, $query, $shop->credentials, bin2hex(random_bytes(16)), now()->timestamp);
        // The same encoding as in the signature.
        $full = $url.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        return $this->call($shop, "{$method} {$path}", $full, fn ($http) => $method === 'GET' ? $http->withHeaders(['Authorization' => $header])->get($full) : $http->withHeaders(['Authorization' => $header])->post($full, $data));
    }

    /**
     * OAuth 1.0a, RFC 5849, with HMAC-SHA256.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $keys
     */
    public static function authorization(string $method, string $url, array $query, array $keys, string $nonce, int $time): string
    {
        $oauth = ['oauth_consumer_key' => $keys['consumer_key'], 'oauth_nonce' => $nonce, 'oauth_signature_method' => 'HMAC-SHA256', 'oauth_timestamp' => (string) $time, 'oauth_token' => $keys['token'], 'oauth_version' => '1.0'];
        $pairs = $query === [] ? [] : explode('&', http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        foreach ($oauth as $k => $v) {
            $pairs[] = $k.'='.rawurlencode((string) $v);
        }

        usort($pairs, fn ($a, $b) => explode('=', $a, 2) <=> explode('=', $b, 2));
        $base = $method.'&'.rawurlencode($url).'&'.rawurlencode(implode('&', $pairs));
        $oauth['oauth_signature'] = base64_encode(hash_hmac('sha256', $base, rawurlencode((string) $keys['consumer_secret']).'&'.rawurlencode((string) $keys['token_secret']), true));

        return 'OAuth '.implode(', ', array_map(fn ($k, $v) => $k.'="'.rawurlencode((string) $v).'"', array_keys($oauth), $oauth));
    }

    /**
     * @param  array<string, mixed>  $o
     * @return array<string, mixed>
     */
    private function read(Integration $shop, array $o): array
    {
        $to = $o['extension_attributes']['shipping_assignments'][0]['shipping']['address'] ?? $o['billing_address'] ?? throw new ShopError('The order has no address.');
        $due = self::amount($o['total_due'] ?? 0);
        $kilo = ($shop->settings['weight_unit'] ?? 'kgs') === 'lbs' ? 0.45359237 : 1.0;

        return [
            'external_id' => (string) $o['entity_id'], 'number' => (string) $o['increment_id'], 'status' => (string) $o['status'], 'ordered_at' => $o['created_at'] ?? null, 'currency' => (string) $o['order_currency_code'],
            'total' => self::amount($o['grand_total'] ?? 0), 'due' => $due, 'method' => (string) ($o['payment']['method'] ?? ''), 'paid' => (float) $due <= 0, 'cancelled' => in_array($o['state'] ?? '', ['canceled', 'closed'], true),
            'weight' => self::kilos((float) ($o['weight'] ?? 0) * $kilo), 'note' => ($o['customer_note'] ?? '') ?: null,
            // A configurable product comes twice: once as itself and once as what was chosen.
            'items' => self::rows($o['items'] ?? [])->reject(fn ($i) => isset($i['parent_item_id']))->map(fn ($i) => ['name' => (string) $i['name'], 'quantity' => (int) $i['qty_ordered']])->values()->all(),
            'receiver' => [
                'name' => self::join($to['firstname'] ?? '', $to['lastname'] ?? ''), 'company' => ($to['company'] ?? '') ?: null, 'phone' => ($to['telephone'] ?? '') ?: null, 'email' => ($to['email'] ?? $o['customer_email'] ?? '') ?: null,
                'line1' => $to['street'][0] ?? null, 'line2' => self::join(...array_slice($to['street'] ?? [], 1)), 'city' => $to['city'] ?? null, 'state' => $to['region'] ?? null, 'postal_code' => $to['postcode'] ?? null, 'country' => $to['country_id'] ?? null,
            ],
        ];
    }
}
