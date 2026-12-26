<?php

namespace App\Modules\Privacy\Jobs;

use App\Modules\Privacy\Purge;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PurgeCompany implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** A large company takes several turns. Each goes on where the last one stopped. */
    public int $tries = 50;

    public int $timeout = 540;

    public int $uniqueFor = 43200;

    public function __construct(private readonly int $tenantId)
    {
        $this->onConnection(config('queue.default') === 'redis' ? 'redis-long' : config('queue.default'))->onQueue('reports');
    }

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(TenantContext $context, Purge $purge): void
    {
        $context->runAsPlatform(function () use ($purge) {
            $tenant = Tenant::query()->findOrFail($this->tenantId);

            if ($tenant->purged_at === null) {
                $purge->run($tenant);
            }
        });
    }
}
