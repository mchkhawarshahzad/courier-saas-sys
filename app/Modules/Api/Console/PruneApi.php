<?php

namespace App\Modules\Api\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneApi extends Command
{
    protected $signature = 'api:prune';

    protected $description = 'Delete remembered answers of the API after one day';

    public function handle(): int
    {
        // In steps, so that no request waits for a long lock.
        while (DB::table('idempotency_keys')->where('expires_at', '<', now())->limit(5000)->delete() > 0);

        return self::SUCCESS;
    }
}
