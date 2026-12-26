<?php

namespace App\Modules\Support\Console;

use App\Modules\Support\Escalation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WatchTickets extends Command
{
    protected $signature = 'tickets:watch';

    protected $description = 'Tell people about late tickets, and close solved ones nobody came back to';

    public function handle(TenantContext $context, Escalation $escalation): int
    {
        $ids = DB::table('tickets')->whereIn('state', ['open', 'solved'])->distinct()->pluck('tenant_id');

        foreach ($context->runAsPlatform(fn () => Tenant::query()->findMany($ids->all())) as $tenant) {
            $context->run($tenant, function () use ($escalation) {
                $escalation->run();
            });
        }

        return self::SUCCESS;
    }
}
