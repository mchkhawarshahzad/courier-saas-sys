<?php

namespace Tests\Feature;

use App\Modules\Shipments\Models\Shipment;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Api;
use Tests\Support\Finance;
use Tests\Support\Races;
use Tests\TestCase;

/** A program without patience sends the same booking again before the first answer has arrived. */
class ApiRaceTest extends TestCase
{
    use Api, DatabaseTruncation, Finance, Races;

    public function test_the_same_booking_arriving_together_is_made_once_and_everyone_gets_its_number(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race');
        $this->branch($tenant, 'LHE');
        $this->branch($tenant, 'KHI', 'Karachi');
        $this->rates($tenant);
        $this->key($tenant, $this->merchant($tenant, ['billing_type' => 'account']));
        File::ensureDirectoryExists($dir = storage_path('framework/testing/api-'.getmypid()));
        $input = ['url' => $this->url($tenant, '/api/v1/shipments'), 'token' => $this->token, 'key' => 'same', 'dir' => $dir, 'body' => [
            'service' => 'STD', 'receiver' => ['name' => 'Rafiq', 'phone' => '+92 300 5550101', 'line1' => '12 Mall Road', 'city' => 'Karachi'], 'pieces' => [['weight' => '1']],
        ]];

        $this->assertSame(['ok' => 5], $this->race(5, 'api', $tenant, ['RACE_INPUT' => json_encode($input)]));
        $answers = array_unique(array_map(fn ($f) => $f->getContents(), File::files($dir)));
        File::deleteDirectory($dir);
        $this->assertCount(1, $answers, implode("\n", $answers));
        $this->assertStringStartsWith('201 ', reset($answers));
        $this->in($tenant, fn () => $this->assertSame(1, Shipment::query()->count()));
        $this->assertSame(1, DB::table('idempotency_keys')->count());
        $this->tearDownRaces();
    }
}
