<?php

namespace App\Modules\Api\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneApi extends Command
{
    protected $signature = 'api:prune';

    protected $description = 'Delete the log of API requests after 30 days, and remembered answers after one';

    public function handle(): int
    {
        // In steps, so that no request waits for a long lock.
        while (DB::table('api_request_logs')->where('created_at', '<', now()->subDays(30))->limit(5000)->delete() > 0);
        while (DB::table('idempotency_keys')->where('expires_at', '<', now())->limit(5000)->delete() > 0);

        return self::SUCCESS;
    }
}
