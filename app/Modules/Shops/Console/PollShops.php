<?php

namespace App\Modules\Shops\Console;

use App\Modules\Shops\BookOrder;
use App\Modules\Shops\ImportOrders;
use App\Modules\Shops\TellShop;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PollShops extends Command
{
    protected $signature = 'shops:poll';

    protected $description = 'Ask shops for changed orders, and queue again what got lost';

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

        $shops = fn ($q) => $q->from('integrations')->where('is_active', true)->whereNull('removed_at');
        $each($shops(DB::query())->where('provider', '!=', 'custom')->orderBy('id')->get(['id', 'tenant_id']), fn ($r) => ImportOrders::dispatch($r->id));
        $each(DB::table('integration_orders as o')->join('integrations as i', 'i.id', '=', 'o.integration_id')->where('i.is_active', true)->whereNull('i.removed_at')->where('i.settings->book', 'auto')->where('o.state', 'waiting')->where('o.updated_at', '<', now()->subMinutes(5))->orderBy('o.id')->limit(1000)->get(['o.id', 'o.tenant_id']), fn ($r) => BookOrder::dispatch($r->id));

        $lost = DB::table('integration_orders')->where('tell_state', 'waiting')->where('tell_next_at', '<', now()->subMinutes(5))->orderBy('id')->limit(1000)->get(['id', 'tenant_id', 'tell_attempts']);
        DB::table('integration_orders')->whereIn('id', $lost->pluck('id'))->where('tell_state', 'waiting')->update(['tell_next_at' => now()->addMinutes(10)]);
        $each($lost, fn ($r) => TellShop::dispatch($r->id, $r->tell_attempts));

        return self::SUCCESS;
    }
}
