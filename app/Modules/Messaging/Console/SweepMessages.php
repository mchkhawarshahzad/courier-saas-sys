<?php

namespace App\Modules\Messaging\Console;

use App\Modules\Api\CallWebhook;
use App\Modules\Messaging\SendMessage;
use App\Modules\Messaging\SpreadHappenings;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Work whose job got lost, because the queue was emptied or a worker died, is put back in the queue. */
class SweepMessages extends Command
{
    protected $signature = 'messages:sweep';

    protected $description = 'Queue messages and webhook calls whose job got lost';

    public function handle(TenantContext $context): int
    {
        $each = function ($rows, callable $queue) use ($context) {
            $tenants = $context->runAsPlatform(fn () => Tenant::query()->findMany($rows->pluck('tenant_id')->unique()->all())->keyBy('id'));
            foreach ($rows as $row) {
                // Not returned: a job is queued when its handle is dropped, and that must happen while the company is known.
                $context->run($tenants[$row->tenant_id], function () use ($queue, $row) {
                    $queue($row);
                });
            }
        };

        $each(DB::table('happenings')->whereNull('spread_at')->where('created_at', '<', now()->subMinute())->distinct()->limit(500)->get(['tenant_id']), fn ($r) => SpreadHappenings::dispatch($r->tenant_id));

        foreach (['messages' => SendMessage::class, 'webhook_deliveries' => CallWebhook::class] as $table => $job) {
            // A planned try has its own job; this only finds rows whose time passed a good while ago.
            $lost = DB::table($table)->where('state', 'waiting')->where('next_at', '<', now()->subMinutes(5))->orderBy('id')->limit(1000)->get(['id', 'tenant_id', 'attempts']);
            DB::table($table)->whereIn('id', $lost->pluck('id'))->where('state', 'waiting')->update(['next_at' => now()->addMinutes(10)]);
            $each($lost, fn ($r) => $job::dispatch($r->id, $r->attempts));
        }

        return self::SUCCESS;
    }
}
