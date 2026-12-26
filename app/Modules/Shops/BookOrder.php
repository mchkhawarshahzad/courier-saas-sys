<?php

namespace App\Modules\Shops;

use App\Modules\Shops\Models\IntegrationOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class BookOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(private readonly int $orderId)
    {
        $this->onQueue('integrations');
    }

    public function handle(ShopOrders $orders): void
    {
        $order = IntegrationOrder::query()->find($this->orderId);

        if ($order !== null && $order->state === 'waiting') {
            $orders->book($order);
        }
    }
}
