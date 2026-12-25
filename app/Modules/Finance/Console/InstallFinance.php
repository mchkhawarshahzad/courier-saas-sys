<?php

namespace App\Modules\Finance\Console;

use App\Modules\Finance\Accounts;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * For companies that existed before the ledger. Sets up their accounts and charges the open shipments of merchants with an account.
 * Cash collected before is not invented: enter what is still owed as an opening entry.
 */
class InstallFinance extends Command
{
    protected $signature = 'finance:install';

    protected $description = 'Set up the accounts of companies that have none yet';

    public function handle(TenantContext $context): int
    {
        $new = $context->runAsPlatform(fn () => Tenant::query()->whereIn('id', DB::table('service_types')->select('tenant_id'))->whereNotIn('id', DB::table('ledger_heads')->select('tenant_id'))->get());

        foreach ($new as $tenant) {
            $context->run($tenant, function () use ($tenant) {
                app(Accounts::class)->install();
                $charged = 0;

                foreach (Shipment::query()->where('payment_method', 'account')->whereNull('closed_at')->select('id')->lazyById(500) as $row) {
                    $charged += DB::transaction(function () use ($row) {
                        $shipment = Shipment::query()->with('service')->lockForUpdate()->findOrFail($row->id);

                        if (! ShipmentMoney::accepted($shipment->status, $shipment->category)) {
                            return 0;
                        }

                        app(ShipmentMoney::class)->chargeShipping($shipment);

                        return 1;
                    }, attempts: 3);
                }

                $this->components->info("{$tenant->name}: accounts set up, {$charged} open shipments charged.");
            });
        }

        $this->components->info("{$new->count()} companies set up.");

        return self::SUCCESS;
    }
}
