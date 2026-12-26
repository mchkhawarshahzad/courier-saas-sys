<?php

namespace App\Modules\Shops;

use App\Modules\Shops\Adapters\CustomShop;
use App\Modules\Shops\Adapters\Magento;
use App\Modules\Shops\Adapters\OpenCart;
use App\Modules\Shops\Adapters\Shopify;
use App\Modules\Shops\Adapters\WooCommerce;

/** Every kind of shop. A new one is a class here and nothing else. */
class ShopCatalogue
{
    /** @var array<string, class-string<ShopAdapter>> */
    public const ALL = ['woocommerce' => WooCommerce::class, 'shopify' => Shopify::class, 'magento' => Magento::class, 'opencart' => OpenCart::class, 'custom' => CustomShop::class];

    public static function adapter(string $provider): ShopAdapter
    {
        return app(self::ALL[$provider]);
    }
}
