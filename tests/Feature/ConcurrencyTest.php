<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\User;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\Operations;
use Tests\TestCase;

/** Real parallel processes against committed data, because a single connection cannot race with itself. */
class ConcurrencyTest extends TestCase
{
    use DatabaseTruncation, Operations;

    private function race(int $workers, string $scenario, Tenant $tenant, array $more = []): array
    {
        $start = (string) (microtime(true) + 1.5); // All workers begin together, after they have booted.
        $env = ['DB_DATABASE' => DB::getDatabaseName(), 'APP_ENV' => 'testing', 'QUEUE_CONNECTION' => 'null', 'CACHE_STORE' => 'array', 'BCRYPT_ROUNDS' => '4', ...$more];
        $results = Process::pool(function ($pool) use ($workers, $scenario, $tenant, $start, $env) {
            for ($i = 0; $i < $workers; $i++) {
                $pool->path(base_path())->env($env)->timeout(30)->command([PHP_BINARY, 'tests/Support/race.php', $scenario, (string) $tenant->id, (string) $i, $start]);
            }
        })->start()->wait();

        return collect(range(0, $workers - 1))->map(fn ($i) => trim($results[$i]->output().$results[$i]->errorOutput()))->countBy()->all();
    }

    public function test_parallel_invites_cannot_pass_the_staff_limit(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race', 'Free trial'); // 3 accounts, 1 used
        $results = $this->race(6, 'invite', $tenant);

        $this->assertSame(['ok' => 2, 'refused' => 4], collect($results)->sortKeys()->all());
        $this->assertSame(3, $this->in($tenant, fn () => User::query()->count()));
    }

    public function test_parallel_renewals_record_one_period(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race', 'Starter');
        $results = $this->race(5, 'renew', $tenant);

        $this->assertSame(['ok' => 1, 'refused' => 4], collect($results)->sortKeys()->all());
        $this->assertSame(1, DB::table('subscription_events')->where('event', 'renewed')->count());
    }

    public function test_a_hundred_thousand_numbers_without_a_duplicate(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race');
        $dir = sys_get_temp_dir().'/race'.uniqid();
        mkdir($dir);

        try {
            $this->assertSame(['ok' => 4], $this->race(4, 'numbers', $tenant, ['RACE_DIR' => $dir]));
            $numbers = array_merge(...array_map(fn ($i) => file("{$dir}/{$i}", FILE_IGNORE_NEW_LINES), range(0, 3)));
            $this->assertCount(100000, $numbers);
            $this->assertCount(100000, array_flip($numbers));
        } finally {
            array_map(unlink(...), glob("{$dir}/*"));
            rmdir($dir);
        }
    }

    public function test_parallel_bookings_and_status_changes(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race');
        $branch = $this->branch($tenant, 'LHE');
        $this->rates($tenant);
        $input = ['RACE_INPUT' => json_encode($this->bookingInput($tenant, $branch))];
        $shipments = fn () => DB::table('shipments')->where('tenant_id', $tenant->id)->count();

        // One request sent five times.
        $this->assertSame(['ok' => 5], $this->race(5, 'book', $tenant, [...$input, 'RACE_SAME' => '1']));
        $this->assertSame(1, $shipments());

        // Two people cancel the same shipment: one event.
        $this->assertSame(['ok' => 1, 'refused' => 4], collect($this->race(5, 'status', $tenant))->sortKeys()->all());
        $this->assertSame(1, DB::table('shipment_events')->where('to_status', 'cancelled')->count());

        // Two places left in the month.
        DB::table('tenant_feature_overrides')->insert(['tenant_id' => $tenant->id, 'feature_key' => 'monthly_shipments', 'value' => 3, 'reason' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['ok' => 2, 'refused' => 4], collect($this->race(6, 'book', $tenant, $input))->sortKeys()->all());
        $this->assertSame(3, $shipments());
        $this->assertSame(3, DB::table('shipments')->distinct()->count('tracking_no'));
    }

    public function test_parallel_domains_cannot_pass_the_limit(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race');
        DB::table('tenant_feature_overrides')->insert(['tenant_id' => $tenant->id, 'feature_key' => 'custom_domains', 'value' => 2, 'reason' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['ok' => 2, 'refused' => 3], collect($this->race(5, 'domain', $tenant))->sortKeys()->all());
        $this->assertSame(2, DB::table('tenant_domains')->where('type', 'custom')->count());
    }

    public function test_parallel_branches_and_merchants_cannot_pass_their_limits(): void
    {
        $this->platformReady();
        $tenant = $this->tenant('race');

        foreach (['branch' => 'branches', 'merchant' => 'merchants'] as $scenario => $feature) {
            DB::table('tenant_feature_overrides')->insert(['tenant_id' => $tenant->id, 'feature_key' => $feature, 'value' => 2, 'reason' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
            $this->assertSame(['ok' => 2, 'refused' => 3], collect($this->race(5, $scenario, $tenant))->sortKeys()->all(), $scenario);
            $this->assertSame(2, DB::table($feature)->where('tenant_id', $tenant->id)->count());
        }
    }

    protected function tearDown(): void
    {
        // Leave nothing behind for tests that rely on an empty database.
        $this->truncateDatabaseTables();
        parent::tearDown();
    }
}
