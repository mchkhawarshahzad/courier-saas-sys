<?php

namespace App\Modules\Operations\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;

class BackUpNow implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 540;

    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onConnection(config('queue.default') === 'redis' ? 'redis-long' : config('queue.default'))->onQueue('reports');
    }

    /** The command tells the admins if it fails. */
    public function handle(): void
    {
        Artisan::call('backup:run');
    }
}
