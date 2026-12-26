<?php

namespace App\Modules\Shops\Http;

use App\Modules\Shops\ImportOrders;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\ShopError;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Shops call here when an order is new or changed. We believe only that something happened, and ask the shop what. */
class ShopHookController
{
    public function __invoke(Request $request, string $shop): Response
    {
        $shop = Integration::query()->where('ulid', $shop)->whereNull('removed_at')->firstOrFail();

        try {
            $id = $shop->adapter()->webhook($shop, $request);
        } catch (ShopError $e) {
            $shop->log('in', 'Webhook', false, $e->getMessage(), [403, null]);
            abort(403);
        }

        if ($id !== null) {
            $shop->log('in', 'Webhook', true, null, [204, null]);
            $shop->is_active && ImportOrders::dispatch($shop->id, $id);
        }

        return response()->noContent();
    }
}
