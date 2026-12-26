<?php

namespace App\Tenancy;

use App\Tenancy\Models\Tenant;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    /** @var list<array{?Tenant, bool}> contexts to return to after each running job */
    private array $stack = [];

    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    public function boot(): void
    {
        Queue::createPayloadUsing(function () {
            $context = $this->context();

            return ['tenancy' => ['tenant_id' => $context->id(), 'platform' => $context->isPlatform()]];
        });

        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            $context = $this->context();
            $this->stack[] = [$context->tenant(), $context->isPlatform()];
            $tenancy = $event->job->payload()['tenancy'] ?? [];

            match (true) {
                isset($tenancy['tenant_id']) => $context->enter(Tenant::query()->findOrFail($tenancy['tenant_id'])),
                $tenancy['platform'] ?? false => $context->enterPlatform(),
                default => $context->forget(),
            };
        });

        Event::listen([JobProcessed::class, JobExceptionOccurred::class], function () {
            [$tenant, $platform] = array_pop($this->stack) ?? [null, false];

            match (true) {
                $tenant !== null => $this->context()->enter($tenant),
                $platform => $this->context()->enterPlatform(),
                default => $this->context()->forget(),
            };
        });
    }

    private function context(): TenantContext
    {
        return $this->app->make(TenantContext::class);
    }
}
