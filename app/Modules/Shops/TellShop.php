<?php

namespace App\Modules\Shops;

use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shops\Models\IntegrationOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** Gives a shop the tracking number and, in the end, the result. Looks at the parcel as it is now, so the order of calls does not matter. */
class TellShop implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds until the next try: 1, 5 and 30 minutes, 2, 6 and 12 hours. */
    public const WAITS = [60, 300, 1800, 7200, 21600, 43200];

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(private readonly int $orderId, private readonly int $attempt)
    {
        $this->onQueue('integrations');
    }

    public function handle(): void
    {
        // Two at once would tell the shop everything twice.
        Cache::lock("shop-tell:{$this->orderId}", 150)->block(60, $this->tell(...));
    }

    private function tell(): void
    {
        $where = ['id' => $this->orderId, 'tell_state' => 'waiting'];
        $mine = IntegrationOrder::query()->where([...$where, 'tell_attempts' => $this->attempt])->update(['tell_attempts' => $this->attempt + 1, 'tell_next_at' => now()->addMinutes(10)]);
        $order = $mine === 1 ? IntegrationOrder::query()->with('shipment', 'integration.tenant')->find($this->orderId) : null;

        if ($order === null || $order->shipment === null) {
            return;
        }

        [$shop, $s] = [$order->integration, $order->shipment];
        // If the parcel moved on meanwhile, the count starts anew and this no longer matches.
        $still = fn () => IntegrationOrder::query()->where([...$where, 'tell_attempts' => $this->attempt + 1]);

        if ($shop->removed_at !== null) {
            $still()->update(['tell_state' => 'failed', 'tell_next_at' => null, 'tell_error' => __('The shop was removed.')]);

            return;
        }

        try {
            if ($order->shipped_told_at === null && $s->category !== StatusCategory::Cancelled) {
                $shop->adapter()->shipped($shop, $order, $s);
                $order->update(['shipped_told_at' => now()]);
            }

            if (($result = ShopOrders::result($s)) !== null && $order->result_told !== $result) {
                $shop->adapter()->finished($shop, $order, $s, $result);
                $order->update(['result_told' => $result]);
            }

            $still()->update(['tell_state' => 'done', 'tell_next_at' => null, 'tell_error' => null]);
        } catch (ShopError $e) {
            $wait = $e->again ? (self::WAITS[$this->attempt] ?? null) : null;
            $changed = $still()->update(['tell_error' => mb_substr($e->getMessage(), 0, 500), ...($wait === null ? ['tell_state' => 'failed', 'tell_next_at' => null] : ['tell_next_at' => now()->addSeconds($wait)])]);

            if ($wait !== null && $changed === 1) {
                self::dispatch($this->orderId, $this->attempt + 1)->delay($wait);
            }
        }
    }
}
