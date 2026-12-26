<?php

namespace Tests\Feature;

use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shops\Models\IntegrationOrder;
use App\Modules\Shops\Shops;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Tests\Support\Finance;
use Tests\Support\Races;
use Tests\TestCase;

class ShopRaceTest extends TestCase
{
    use DatabaseTruncation, Finance, Races;

    public function test_an_order_arriving_several_ways_at_once_is_booked_once(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race');
        $this->branch($tenant, 'LHE');
        $this->branch($tenant, 'KHI', 'Karachi');
        $this->rates($tenant);
        $merchant = $this->merchant($tenant, ['billing_type' => 'account']);
        $this->in($tenant, fn () => app(Shops::class)->add($this->owner($tenant), $merchant, 'custom', 'Shop', null, [], ['book' => 'auto', 'service' => 'STD']));
        $order = ['external_id' => '1', 'number' => '1', 'status' => 'open', 'ordered_at' => null, 'currency' => 'PKR', 'total' => '900', 'due' => '900', 'method' => 'cod', 'paid' => false, 'cancelled' => false, 'weight' => '1', 'note' => null, 'items' => [], 'receiver' => ['name' => 'Rafiq', 'phone' => '+92 300 5550101', 'line1' => '12 Mall Road', 'city' => 'Karachi', 'country' => 'PK']];

        $this->assertSame(['ok' => 6], $this->race(6, 'shop', $tenant, ['RACE_INPUT' => json_encode($order)]));
        $this->in($tenant, fn () => $this->assertSame([1, 1], [Shipment::query()->count(), IntegrationOrder::query()->count()]));
        $this->tearDownRaces();
    }
}
