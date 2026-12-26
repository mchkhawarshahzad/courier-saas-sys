<?php

namespace App\Modules\Dispatch\Console;

use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Routes;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class WatchRoutes extends Command
{
    protected $signature = 'routes:watch';

    protected $description = 'Count arrival times of riders on the road again, and warn of stops that will be late';

    public function handle(TenantContext $context, Routes $routes): int
    {
        $ids = DB::table('runs')->where('status', 'started')->distinct()->pluck('tenant_id');

        foreach ($context->runAsPlatform(fn () => Tenant::query()->findMany($ids->all())) as $tenant) {
            $context->run($tenant, function () use ($routes) {
                foreach (Run::query()->where('status', 'started')->where('started_at', '>', now()->subDays(2))->get() as $run) {
                    try {
                        $routes->refresh($run);
                    } catch (Throwable $e) {
                        report($e); // The other riders are still on the road.
                    }
                }
            });
        }

        return self::SUCCESS;
    }
}
