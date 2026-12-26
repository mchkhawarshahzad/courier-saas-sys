<?php

namespace App\Modules\Carriers;

use App\Modules\Carriers\Adapters\Aramex;
use App\Modules\Carriers\Adapters\Dhl;
use App\Modules\Carriers\Adapters\Fedex;
use App\Modules\Carriers\Adapters\Manual;
use App\Modules\Carriers\Adapters\Partner;
use App\Modules\Carriers\Adapters\Ups;

/** Every carrier we can talk to. An account is switched on only after the carrier itself has accepted its credentials. */
class CarrierCatalogue
{
    /** @var array<string, class-string<CarrierAdapter>> */
    public const ALL = ['partner' => Partner::class, 'dhl' => Dhl::class, 'fedex' => Fedex::class, 'ups' => Ups::class, 'aramex' => Aramex::class, 'manual' => Manual::class];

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
