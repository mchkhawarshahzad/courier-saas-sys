<?php

namespace App\Modules\Shops;

use App\Modules\Shops\Models\Integration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Asks a shop for one order, or for all that changed. The regular round also finds what a lost webhook was about. */
class ImportOrders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /** @param  int|null  $since  a moment; without it, from where the last round ended */
    public function __construct(private readonly int $shopId, private readonly ?string $order = null, private readonly ?int $since = null)
    {
        $this->onQueue('integrations');
    }

    public function handle(ShopOrders $orders): void
    {
        $shop = Integration::query()->with('user', 'merchant', 'tenant')->whereNull('removed_at')->where('is_active', true)->find($this->shopId);

        if ($shop === null) {
            return;
        }

        if ($this->order !== null) {
            try {
                $o = $shop->adapter()->order($shop, $this->order);
                $o === null ?: $orders->take($shop, $o);
            } catch (ShopError) {
                // It is in the log, and the next round asks again.
            }

            return;
        }

        Cache::lock("shop-import:{$shop->id}", 320)->get(fn () => $this->round($shop, $orders));
    }

    private function round(Integration $shop, ShopOrders $orders): void
    {
        $started = now();
        // Back a little: clocks differ, and a shop may finish writing an order late.
        $since = Carbon::createFromTimestamp($this->since ?? ($shop->imported_until ?? $shop->created_at)->getTimestamp() - 600);

        try {
            foreach ($shop->adapter()->orders($shop, $since) as $o) {
                $orders->take($shop, $o);
            }

            $shop->update(['imported_until' => $started, 'failing_since' => null, 'error' => null]);
        } catch (ShopError $e) {
            $shop->update(['failing_since' => $shop->failing_since ?? $started, 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }
    }
}
