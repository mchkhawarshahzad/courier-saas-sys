<?php

namespace App\Modules\Carriers;

use App\Modules\Carriers\Adapters\Partner;

/** Every carrier we can talk to. DHL, FedEx, UPS and Aramex join here in phase 8, each with an account to test with. */
class CarrierCatalogue
{
    /** @var array<string, class-string<CarrierAdapter>> */
    public const ALL = ['partner' => Partner::class];

    public const ABILITIES = ['rates' => 'Prices', 'booking' => 'Booking', 'label' => 'Labels', 'tracking' => 'Tracking', 'cancellation' => 'Cancellation', 'pickup' => 'Pickups'];

    public static function adapter(string $carrier): CarrierAdapter
    {
        return app(self::ALL[$carrier]);
    }
}
