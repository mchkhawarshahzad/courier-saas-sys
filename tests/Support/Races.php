<?php

namespace Tests\Support;

use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/** Starts the workers of race.php at the same moment. Needs committed data. */
trait Races
{
    protected function race(int $workers, string $scenario, Tenant $tenant, array $more = []): array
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

    /** Committed rows must not reach the tests that run after this one in the same process. */
    protected function tearDownRaces(): void
    {
        $this->truncateDatabaseTables();
    }
}
