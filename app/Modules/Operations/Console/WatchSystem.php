<?php

namespace App\Modules\Operations\Console;

use App\Modules\Operations\Alerts;
use App\Modules\Operations\Models\Backup;
use App\Modules\Operations\Models\SystemIssue;
use App\Modules\Operations\RouteTimes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WatchSystem extends Command
{
    /** Failed jobs within an hour that are more than bad luck. */
    private const MANY = 10;

    protected $signature = 'system:watch';

    protected $description = 'Write down the times of pages, and tell the admins about new faults';

    public function handle(RouteTimes $times, Alerts $alerts): int
    {
        if (config('monitoring.times')) {
            $times->store();
        }

        $new = SystemIssue::query()->where('kind', 'error')->whereNull('told_at')->whereNull('solved_at')->orderByDesc('times')->limit(200)->get();

        if ($new->isNotEmpty()) {
            SystemIssue::query()->whereIn('id', $new->modelKeys())->update(['told_at' => now()]);
            $lines = $new->take(10)->map(fn ($i) => "{$i->title} ({$i->place}, {$i->times} times)")->all();
            $alerts->send('faults:'.now()->format('YmdHi'), $new->count() === 1 ? 'A new fault' : "{$new->count()} new faults", $lines, 1);
        }

        $failed = DB::table('failed_jobs')->where('failed_at', '>', now()->subHour())->count();

        if ($failed >= self::MANY) {
            $alerts->send('jobs', "{$failed} background jobs failed within an hour", ['Look at the reasons, and try them again when the cause is solved.']);
        }

        if (app()->isProduction() && $trouble = Backup::trouble()) {
            $alerts->send('backup', 'The backup is late', [$trouble]);
        }

        DB::table('route_hours')->where('hour', '<', now()->subDays(30))->limit(5000)->delete();
        DB::table('system_issues')->where('last_at', '<', now()->subDays(90))->limit(1000)->delete();

        return self::SUCCESS;
    }
}
