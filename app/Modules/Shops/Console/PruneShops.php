<?php

namespace App\Modules\Shops\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneShops extends Command
{
    protected $signature = 'shops:prune';

    protected $description = 'Delete the log of shops after 30 days, and names and addresses in finished orders after 90';

    public function handle(): int
    {
        while (DB::table('integration_logs')->where('created_at', '<', now()->subDays(30))->limit(5000)->delete() > 0);
        // The row itself stays: it is what keeps an order from being booked a second time.
        while (DB::table('integration_orders')->whereNotNull('data')->where('updated_at', '<', now()->subDays(90))->limit(2000)->update(['data' => null, 'updated_at' => DB::raw('updated_at')]) > 0);

        return self::SUCCESS;
    }
}
