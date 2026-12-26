<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Entitlements;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** One row per company and day. Hourly, because days end at another time in every time zone. */
class RecordUsage extends Command
{
    protected $signature = 'usage:record {--days=1 : how many finished days to look back}';

    protected $description = 'Write down how much each company used on the days that are over';

    public function handle(TenantContext $context, Entitlements $entitlements): int
    {
        $context->runAsPlatform(function () use ($entitlements) {
            Tenant::query()->whereIn('status', [TenantStatus::Active, TenantStatus::Suspended])->chunkById(200, function ($tenants) use ($entitlements) {
                foreach ($tenants as $tenant) {
                    for ($back = 1; $back <= max(1, (int) $this->option('days')); $back++) {
                        $this->day($tenant, $back, $entitlements);
                    }
                }
            });
        });

        return self::SUCCESS;
    }

    private function day(Tenant $tenant, int $back, Entitlements $entitlements): void
    {
        $start = now($tenant->timezone)->subDays($back)->startOfDay();
        $day = $start->toDateString();

        if ($start->copy()->endOfDay()->lessThan($tenant->created_at) || DB::table('tenant_usage_days')->where('tenant_id', $tenant->id)->where('day', $day)->exists()) {
            return;
        }

        $within = fn (string $table, string $column) => DB::table($table)->where('tenant_id', $tenant->id)->where($column, '>=', $start->copy()->utc())->where($column, '<', $start->copy()->addDay()->utc());
        DB::table('tenant_usage_days')->insertOrIgnore([
            'tenant_id' => $tenant->id, 'day' => $day,
            'shipments' => $within('shipments', 'created_at')->count(),
            'delivered' => $within('shipments', 'delivered_at')->count(),
            'api_requests' => $within('api_request_logs', 'created_at')->count(),
            'people' => $within('audit_logs', 'created_at')->where('action', 'auth.signed_in')->distinct()->count('actor_id'),
            ...collect(['staff' => 'staff_users', 'riders' => 'riders', 'branches' => 'branches', 'merchants' => 'merchants', 'storage_mb' => 'storage_mb'])->map(fn (string $f) => (int) $entitlements->usage($tenant, $f))->all(),
        ]);
    }
}
