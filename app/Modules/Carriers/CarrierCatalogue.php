<?php

namespace App\Modules\Carriers;

use App\Modules\Carriers\Adapters\Manual;
use App\Modules\Carriers\Adapters\Partner;

/** Every carrier we can talk to. DHL, FedEx, UPS and Aramex join here in phase 8, each with an account to test with. */
class CarrierCatalogue
{
    /** @var array<string, class-string<CarrierAdapter>> */
    public const ALL = ['partner' => Partner::class, 'manual' => Manual::class];

    public const ABILITIES = ['rates' => 'Prices', 'booking' => 'Booking', 'label' => 'Labels', 'tracking' => 'Tracking', 'cancellation' => 'Cancellation', 'pickup' => 'Pickups'];

    /** @return list<string> carriers that can do this */
    public static function able(string $what): array
    {
        return array_keys(array_filter(self::ALL, fn (string $c) => in_array($what, $c::CAN, true)));
    }

    public static function adapter(string $carrier): CarrierAdapter
    {
        return app(self::ALL[$carrier]);
    }
}
