<?php

namespace App\Modules\Shops\Adapters;

use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\ShopAdapter;
use App\Modules\Shops\ShopError;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The REST API wc/v3 of WooCommerce 5.8 or newer. */
class WooCommerce extends ShopAdapter
{
    public const LABEL = 'WooCommerce';

    public const FIELDS = ['key' => ['Consumer key', false, true, 'It starts with ck_'], 'secret' => ['Consumer secret', true, true, 'It starts with cs_']];

    public const DEFAULTS = ['statuses' => 'processing', 'cod' => 'cod', 'delivered' => 'completed', 'returned' => ''];

    public const STEPS = ['Open WooCommerce, Settings, Advanced, REST API in your WordPress and add a key.', 'Choose an administrator or shop manager as its user, and Read/Write as its rights.', 'Copy both parts here.'];

    private const TOPICS = ['order.created', 'order.updated'];

    public function check(Integration $shop): string
    {
        $this->json($this->rest($shop, 'get', 'orders', ['per_page' => 1]));
        $unit = $this->json($this->rest($shop, 'get', 'settings/products/woocommerce_weight_unit'))['value'] ?? 'kg';
        $shop->settings = [...$shop->settings, 'weight_unit' => $unit];

        return (string) parse_url($this->base($shop), PHP_URL_HOST);
    }

    public function connect(Integration $shop): void
    {
        $secret = $shop->credentials['hook_secret'] ?? bin2hex(random_bytes(20));
        $known = $shop->credentials['hooks'] ?? [];

        foreach (self::TOPICS as $topic) {
            $known[$topic] ??= $this->json($this->rest($shop, 'post', 'webhooks', ['name' => "{$shop->tenant->name}: {$topic}", 'topic' => $topic, 'delivery_url' => $shop->hookUrl(), 'secret' => $secret, 'status' => 'active']))['id'];
            // Kept after each one, so a second attempt adds only what is missing.
            $shop->update(['credentials' => [...$shop->credentials, 'hook_secret' => $secret, 'hooks' => $known]]);
        }
    }

    public function disconnect(Integration $shop): void
    {
        foreach ($shop->credentials['hooks'] ?? [] as $id) {
            $this->rest($shop, 'delete', "webhooks/{$id}?force=true");
        }
    }

    public function orders(Integration $shop, Carbon $since): iterable
    {
        for ($page = 1; $page <= 100; $page++) {
            $rows = $this->json($this->rest($shop, 'get', 'orders', ['modified_after' => $since->utc()->format('Y-m-d\TH:i:s'), 'dates_are_gmt' => 'true', 'per_page' => 50, 'page' => $page, 'orderby' => 'id', 'order' => 'asc']));
            $weights = $this->weights($shop, $rows);

            foreach ($rows as $row) {
                yield $this->read($shop, $row, $weights);
            }

            if (count($rows) < 50) {
                return;
            }
        }
    }

    public function order(Integration $shop, string $id): ?array
    {
        $row = $this->json($this->rest($shop, 'get', 'orders/'.(int) $id));

        return $this->read($shop, $row, $this->weights($shop, [$row]));
    }

    public function webhook(Integration $shop, Request $request): ?string
    {
        $body = $request->getContent();

        // The first call after a webhook is made carries only this, without a signature. It asks for nothing.
        if (preg_match('/^webhook_id=\d+\z/', $body)) {
            return null;
        }

        $secret = (string) ($shop->credentials['hook_secret'] ?? '');

        if ($secret === '' || ! hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), (string) $request->header('X-WC-Webhook-Signature'))) {
            throw new ShopError('The signature is wrong.');
        }

        return is_numeric($id = $request->json('id')) ? (string) (int) $id : null;
    }

    public function shipped(Integration $shop, IntegrationOrder $order, Shipment $shipment): void
    {
        $t = $this->tracking($shop, $shipment);
        $row = $this->json($this->rest($shop, 'get', "orders/{$order->external_id}"));

        // An answer that got lost must not lead to a second email to the customer.
        if (self::rows($row['meta_data'] ?? [])->contains(fn ($m) => ($m['key'] ?? '') === '_courier_tracking_number' && ($m['value'] ?? '') === $t['number'])) {
            return;
        }

        $this->rest($shop, 'put', "orders/{$order->external_id}", ['meta_data' => [['key' => '_courier_tracking_number', 'value' => $t['number']], ['key' => '_courier_tracking_url', 'value' => $t['url']]]]);
        $this->rest($shop, 'post', "orders/{$order->external_id}/notes", ['note' => "{$t['company']}: {$t['number']} {$t['url']}", 'customer_note' => true]);
    }

    public function finished(Integration $shop, IntegrationOrder $order, Shipment $shipment, string $result): void
    {
        $status = $shop->setting($result);
        $paid = $result === 'delivered' && $this->collects($shop, $order);

        if ($status !== '' || $paid) {
            $this->rest($shop, 'put', "orders/{$order->external_id}", array_filter(['status' => $status, 'set_paid' => $paid]));
        }

        $this->rest($shop, 'post', "orders/{$order->external_id}/notes", ['note' => "{$shop->tenant->name}: {$shipment->tracking_no} ".($result === 'delivered' ? 'was delivered.' : 'came back.')]);
    }

    /** @param  array<string, mixed>  $data */
    private function rest(Integration $shop, string $method, string $path, array $data = []): Response
    {
        $url = $this->base($shop)."/wp-json/wc/v3/{$path}";

        return $this->call($shop, strtoupper($method).' '.$path, $url, fn ($http) => $http->withBasicAuth((string) $shop->credentials['key'], (string) $shop->credentials['secret'])->{$method}($url, $data));
    }

    /**
     * An order has no weight, but its products may.
     *
     * @param  array<array-key, mixed>  $orders
     * @return array<int, float> kilograms by product
     */
    private function weights(Integration $shop, array $orders): array
    {
        $ids = self::rows($orders)->flatMap(fn ($o) => array_column($o['line_items'] ?? [], 'product_id'))->filter()->unique();
        $kilo = ['kg' => 1.0, 'g' => 0.001, 'lbs' => 0.45359237, 'oz' => 0.028349523125][$shop->settings['weight_unit'] ?? 'kg'] ?? 1.0;
        $found = [];

        foreach ($ids->chunk(100) as $some) {
            foreach ($this->json($this->rest($shop, 'get', 'products', ['include' => $some->implode(','), 'per_page' => 100, '_fields' => 'id,weight'])) as $p) {
                $found[(int) $p['id']] = (float) ($p['weight'] ?? 0) * $kilo;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $o
     * @param  array<int, float>  $weights
     * @return array<string, mixed>
     */
    private function read(Integration $shop, array $o, array $weights): array
    {
        $to = filled($o['shipping']['address_1'] ?? null) ? $o['shipping'] : $o['billing'];
        $lines = self::rows($o['line_items'] ?? []);
        // Half a weight is worse than none.
        $known = $lines->isNotEmpty() && $lines->every(fn ($l) => ($weights[(int) $l['product_id']] ?? 0) > 0);
        $cod = strcasecmp((string) $o['payment_method'], $shop->setting('cod')) === 0;
        $paid = filled($o['date_paid_gmt'] ?? null) || ! $cod;

        return [
            'external_id' => (string) $o['id'], 'number' => (string) $o['number'], 'status' => (string) $o['status'], 'ordered_at' => $o['date_created_gmt'] ?? null, 'currency' => (string) $o['currency'],
            'total' => self::amount($o['total']), 'due' => $paid ? '0.0000' : self::amount($o['total']), 'method' => (string) $o['payment_method'], 'paid' => $paid, 'cancelled' => in_array($o['status'], ['cancelled', 'refunded', 'failed', 'trash'], true),
            'weight' => $known ? self::kilos($lines->sum(fn ($l) => $weights[(int) $l['product_id']] * (float) $l['quantity'])) : null, 'note' => self::plain($o['customer_note']),
            'items' => $lines->map(fn ($l) => ['name' => (string) self::plain($l['name']), 'quantity' => (int) $l['quantity']])->all(),
            'receiver' => array_map(self::plain(...), [
                'name' => self::join($to['first_name'] ?? '', $to['last_name'] ?? ''), 'company' => $to['company'] ?? null, 'phone' => ($to['phone'] ?? '') ?: ($o['billing']['phone'] ?? null), 'email' => $o['billing']['email'] ?? null,
                'line1' => $to['address_1'] ?? null, 'line2' => $to['address_2'] ?? null, 'city' => $to['city'] ?? null, 'state' => $to['state'] ?? null, 'postal_code' => $to['postcode'] ?? null, 'country' => $to['country'] ?? null,
            ]),
        ];
    }
}
