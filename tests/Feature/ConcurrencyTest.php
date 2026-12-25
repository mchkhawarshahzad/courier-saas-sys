<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\User;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Real parallel processes against committed data, because a single connection cannot race with itself. */
class ConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private function race(int $workers, string $scenario, Tenant $tenant): array
    {
        $start = (string) (microtime(true) + 1.5); // All workers begin together, after they have booted.
        $env = ['DB_DATABASE' => DB::getDatabaseName(), 'APP_ENV' => 'testing', 'QUEUE_CONNECTION' => 'null', 'CACHE_STORE' => 'array', 'BCRYPT_ROUNDS' => '4'];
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

    protected function tearDown(): void
    {
        // Leave nothing behind for tests that rely on an empty database.
        $this->truncateDatabaseTables();
        parent::tearDown();
    }
}
