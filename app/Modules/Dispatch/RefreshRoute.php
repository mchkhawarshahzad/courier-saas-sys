<?php

namespace App\Modules\Dispatch;

use App\Modules\Dispatch\Models\Run;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Several results in a row need one count. */
class RefreshRoute implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $uniqueFor = 120;

    public function __construct(private readonly int $tenant, private readonly int $run) {}

    public function uniqueId(): string
    {
        return (string) $this->run;
    }

    public function handle(TenantContext $context, Routes $routes): void
    {
        $tenant = $context->runAsPlatform(fn () => Tenant::query()->find($this->tenant));
        $tenant && $context->run($tenant, function () use ($routes) {
            $run = Run::query()->find($this->run);
            $run && $routes->refresh($run);
        });
    }
}
