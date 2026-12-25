<?php

namespace App\Modules\Messaging\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneMessages extends Command
{
    protected $signature = 'messages:prune';

    protected $description = 'Delete messages after 90 days, and events and webhook calls after 30';

    public function handle(): int
    {
        foreach (['messages' => 90, 'webhook_deliveries' => 30, 'happenings' => 30] as $table => $days) {
            while (DB::table($table)->where('created_at', '<', now()->subDays($days))->limit(5000)->delete() > 0);
        }

        return self::SUCCESS;
    }
}
