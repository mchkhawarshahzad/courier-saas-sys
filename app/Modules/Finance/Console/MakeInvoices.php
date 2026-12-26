<?php

namespace App\Modules\Finance\Console;

use App\Modules\Finance\BillingRun;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class MakeInvoices extends Command
{
    protected $signature = 'finance:invoice';

    protected $description = 'Make the weekly and monthly invoices of periods that are over';

    public function handle(TenantContext $context): int
    {
        $tenants = $context->runAsPlatform(fn () => Tenant::query()->whereHas('subscription', fn ($q) => $q->whereIn('status', ['trialing', 'active', 'grace']))->get());
        $made = $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $made += $context->run($tenant, fn () => app(BillingRun::class)->run());
            } catch (Throwable $e) {
                // One company must not stop the others.
                report($e);
                $failed++;
            }
        }

        $this->components->info("Made {$made} invoices.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
