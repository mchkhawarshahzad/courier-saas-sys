<?php

namespace App\Modules\Messaging\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneMessages extends Command
{
    protected $signature = 'messages:prune';

    protected $description = 'Delete the events that messages were made from after 30 days';

    public function handle(): int
    {
        // Messages and webhook calls go when the company's own time is over: data:prune.
        while (DB::table('happenings')->where('created_at', '<', now()->subDays(30))->limit(5000)->delete() > 0);

        return self::SUCCESS;
    }
}
