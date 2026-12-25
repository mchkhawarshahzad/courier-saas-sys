<?php

namespace App\Modules\Shipments\Console;

use App\Modules\Shipments\OperationsDefaults;
use App\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

class PrepareTenants extends Command
{
    protected $signature = 'operations:install';

    protected $description = 'Give companies from before the shipment module their default statuses and services';

    public function handle(OperationsDefaults $defaults): int
    {
        $done = 0;

        Tenant::query()->chunkById(200, function ($tenants) use ($defaults, &$done) {
            foreach ($tenants as $tenant) {
                $done += $defaults->install($tenant) ? 1 : 0;
            }
        });

        $this->components->info("Prepared {$done} companies.");

        return self::SUCCESS;
    }
}
