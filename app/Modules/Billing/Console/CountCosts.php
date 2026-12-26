<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\ProviderCosts;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

class CountCosts extends Command
{
    protected $signature = 'billing:costs {--month= : a month such as 2026-06}';

    protected $description = 'Work out what providers of add-ons cost this month';

    public function handle(TenantContext $context, ProviderCosts $costs): int
    {
        $months = $this->option('month') ? [now()->parse($this->option('month').'-01')] : [now(), ...(now()->day <= 5 ? [now()->subMonthNoOverflow()] : [])];
        $context->runAsPlatform(fn () => array_map(fn ($m) => $costs->month($m), $months));

        return self::SUCCESS;
    }
}
