<?php

namespace App\Modules\Shops\Adapters;

use App\Modules\Api\Webhooks;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\ShopAdapter;
use App\Modules\Shops\ShopError;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** OpenCart 4.1 with our extension (resources/shops/opencart), because its own API has no orders to read. Both sides sign with one secret. */
class OpenCart extends ShopAdapter
{
    public const LABEL = 'OpenCart';

    public const DEFAULTS = ['statuses' => 'Pending,Processing', 'cod' => 'cod.cod', 'delivered' => 'Complete', 'returned' => ''];

    public const STEPS = ['Download the extension and upload it in OpenCart under Extensions, Installer. Install it there.', 'Under Extensions, Extensions, Modules install Courier and open its settings.', 'Enter the address and the secret from this page, switch it on and save.', 'Come back here and press Check the connection.'];

    public function check(Integration $shop): string
    {
        return (string) ($this->ask($shop, 'ping')['name'] ?? '');
    }

    public function orders(Integration $shop, Carbon $since): iterable
    {
        $after = 0;

        do {
            $rows = $this->ask($shop, 'orders', ['since' => $since->timestamp, 'after' => $after])['orders'];

            foreach ($rows as $row) {
                $after = (int) $row['external_id'];
                yield $this->read($shop, $row);
            }
        } while (count($rows) === 50);
    }

    public function order(Integration $shop, string $id): ?array
    {
        $row = $this->ask($shop, 'orders', ['id' => (int) $id])['orders'][0] ?? null;

        return $row === null ? null : $this->read($shop, $row);
    }

    public function webhook(Integration $shop, Request $request): ?string
    {
        $secret = (string) ($shop->credentials['secret'] ?? '');
        $header = (string) $request->header('X-Courier-Signature');

        if ($secret === '' || ! preg_match('/^t=(\d+),/', $header, $m) || abs(now()->timestamp - (int) $m[1]) > 300 || ! hash_equals(Webhooks::sign($request->getContent(), $secret, (int) $m[1]), $header)) {
            throw new ShopError('The signature is wrong.');
        }

        return is_numeric($id = $request->json('order_id')) ? (string) (int) $id : null;
    }

    public function shipped(Integration $shop, IntegrationOrder $order, Shipment $shipment): void
    {
        $t = $this->tracking($shop, $shipment);
        $this->ask($shop, 'note', ['id' => (int) $order->external_id, 'status' => '', 'comment' => "{$t['company']}: {$t['number']} {$t['url']}", 'notify' => true]);
    }

    public function finished(Integration $shop, IntegrationOrder $order, Shipment $shipment, string $result): void
    {
        $this->ask($shop, 'note', ['id' => (int) $order->external_id, 'status' => $shop->setting($result), 'comment' => "{$shipment->tracking_no} ".($result === 'delivered' ? 'was delivered'.($this->collects($shop, $order) ? ' and paid.' : '.') : 'came back.'), 'notify' => false]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ask(Integration $shop, string $action, array $data = []): array
    {
        $url = $this->base($shop).'/index.php?route=extension/courier/api/courier';
        $body = (string) json_encode(['action' => $action, ...$data], JSON_UNESCAPED_UNICODE);
        $sign = Webhooks::sign($body, (string) $shop->credentials['secret'], now()->timestamp);

        return $this->json($this->call($shop, $action, $url, fn ($http) => $http->withHeaders(['X-Courier-Signature' => $sign])->withBody($body, 'application/json')->post($url)));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function read(Integration $shop, array $row): array
    {
        $cod = strcasecmp((string) $row['method'], $shop->setting('cod')) === 0;

        return [...$row, 'total' => self::amount($row['total']), 'due' => $cod ? self::amount($row['total']) : '0.0000', 'paid' => ! $cod, 'weight' => self::kilos((float) $row['weight'])];
    }
}
