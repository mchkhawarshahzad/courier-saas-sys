<?php

namespace Tests\Feature;

use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\RiderApp\Models\RiderAction;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Finance;
use Tests\Support\Races;
use Tests\TestCase;

/** A phone with a bad connection sends its batch again while the first one is still at work. */
class RiderAppRaceTest extends TestCase
{
    use DatabaseTruncation, Finance, Races;

    public function test_the_same_batch_arriving_together_counts_once(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race');
        $this->owner($tenant);
        $branch = $this->branch($tenant, 'LHE');
        $this->rates($tenant);
        $rider = $this->rider($tenant, $branch);
        $shipment = $this->ready($tenant, $branch, ['merchant' => $this->merchant($tenant, ['billing_type' => 'account'])->ulid, 'payment_method' => 'account', 'cod_amount' => '1500']);
        $this->sendOut($tenant, $rider, $shipment);
        $batch = [
            ['uuid' => (string) Str::uuid(), 'kind' => 'stop.deliver', 'at' => now()->toIso8601String(), 'data' => ['stop' => $this->stopOf($tenant, $shipment)->ulid, 'recipient' => 'Rafiq', 'collected' => '1500']],
            ['uuid' => (string) Str::uuid(), 'kind' => 'run.finish', 'at' => now()->toIso8601String(), 'data' => ['run' => $this->stopOf($tenant, $shipment)->run->ulid]],
        ];

        $this->assertSame(['ok' => 4], $this->race(4, 'phone', $tenant, ['RACE_INPUT' => json_encode($batch)]));
        $this->in($tenant, function () {
            $this->assertSame([1, 1, 2], [ProofOfDelivery::query()->count(), CashCollection::query()->count(), RiderAction::query()->where('status', 'done')->count()]);
        });
        $this->assertSame('1500.00', $this->holds($tenant, 'rider_cash'));
        $this->assertSame(1, DB::table('delivery_attempts')->count());
        $this->tearDownRaces();
    }
}
