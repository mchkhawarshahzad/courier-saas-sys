<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeploymentTest extends TestCase
{
    /** Jobs on a queue without a worker would wait for ever, and no other test would notice. */
    public function test_every_queue_has_a_worker(): void
    {
        $jobs = collect(File::allFiles(app_path()))->map(fn ($f) => $f->getContents())->filter(fn ($c) => str_contains($c, "onQueue('"));
        $used = $jobs->map(fn ($c) => Str::match("/onQueue\('([a-z-]+)'\)/", $c))->unique();
        // Redis gives a job to a second worker after this time, whether or not the first is still at it.
        $long = $jobs->filter(fn ($c) => (int) Str::match('/\$timeout = (\d+)/', $c) >= config('queue.connections.redis.retry_after'))->map(fn ($c) => Str::match("/onQueue\('([a-z-]+)'\)/", $c))->unique();
        $this->assertGreaterThan(3, $used->count());

        foreach (['deployment/supervisor.conf', 'docs/INSTALLATION.md'] as $file) {
            preg_match_all('/--queue=([a-z,-]+)/', File::get(base_path($file)), $m);
            $served = explode(',', implode(',', $m[1]));

            preg_match_all('/queue:work redis-long --queue=([a-z,-]+)/', File::get(base_path($file)), $m);
            $this->assertEqualsCanonicalizing($long->values()->all(), explode(',', implode(',', $m[1])), $file);

            foreach ($used->push('default')->unique() as $queue) {
                $this->assertContains($queue, $served, "{$file} has no worker for the queue {$queue}.");
            }
        }
    }
}
