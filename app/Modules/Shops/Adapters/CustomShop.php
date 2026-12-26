<?php

namespace App\Modules\Shops\Adapters;

use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\ShopAdapter;
use Illuminate\Support\Carbon;

/** A website of the merchant's own: it sends orders with POST /api/v1/orders and hears of the rest by webhook. */
class CustomShop extends ShopAdapter
{
    public const LABEL = 'Your own website or program';

    public const HAS_URL = false;

    public const POLLS = false;

    public const STEPS = ['Make a key that may send orders, under API and webhooks.', 'Send each order to the address below. The documentation has clients for PHP, JavaScript and Python.', 'Add a webhook to hear when a parcel moves.'];

    public function check(Integration $shop): string
    {
        return $shop->name;
    }

    public function orders(Integration $shop, Carbon $since): iterable
    {
        return [];
    }

    public function order(Integration $shop, string $id): ?array
    {
        return null;
    }
}
