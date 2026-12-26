<?php

namespace App\Modules\Sla\Console;

use App\Modules\Sla\Slas;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WatchSlas extends Command
{
    protected $signature = 'sla:watch';

    protected $description = 'Write down which promises of service were missed';

    public function handle(TenantContext $context, Slas $slas): int
    {
        $ids = DB::table('shipment_slas')->whereNull('breached_at')->whereIn('state', ['running', 'held'])->where('due_at', '<', now())->distinct()->pluck('tenant_id');

        foreach ($context->runAsPlatform(fn () => Tenant::query()->findMany($ids->all())) as $tenant) {
            $context->run($tenant, fn () => $slas->watch());
        }

        return self::SUCCESS;
    }
}
