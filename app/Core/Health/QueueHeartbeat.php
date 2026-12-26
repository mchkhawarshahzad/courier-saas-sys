<?php

namespace App\Core\Health;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Proves that a worker is taking jobs. */
class QueueHeartbeat implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Cache::put(HealthController::QUEUE_KEY, now()->timestamp, 3600);
    }
}
