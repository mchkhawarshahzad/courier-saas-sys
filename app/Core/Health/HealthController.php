<?php

namespace App\Core\Health;

use App\Modules\Operations\Models\Backup;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Readiness of everything the application depends on. /up only says that PHP
 * answers; this says the platform can do its work.
 */
class HealthController
{
    public const SCHEDULER_KEY = 'health:scheduler';

    public const QUEUE_KEY = 'health:queue';

    public function __invoke(): JsonResponse
    {
        $checks = $this->checks();
        $healthy = ! in_array('failed', $checks, true);

        return response()->json(['status' => $healthy ? 'ok' : 'failed', 'checks' => $checks], $healthy ? 200 : 503);
    }

    /** @return array<string, string> */
    public function checks(): array
    {
        return [
            'database' => $this->check(fn () => DB::select('select 1') !== []),
            'cache' => $this->check(function () {
                $value = Str::random(8);
                Cache::put('health:probe', $value, 10);

                return Cache::get('health:probe') === $value;
            }),
            'storage' => $this->check(function () {
                $disk = Storage::disk(config('tenancy.disk'));

                return $disk->put('health/probe.txt', 'ok') && $disk->get('health/probe.txt') === 'ok';
            }),
            'scheduler' => $this->check(fn () => Cache::get(self::SCHEDULER_KEY, 0) > now()->subMinutes(5)->timestamp),
            'queue' => $this->check(fn () => Cache::get(self::QUEUE_KEY, 0) > now()->subMinutes(10)->timestamp),
            ...(app()->isProduction() ? ['backup' => $this->check(fn () => Backup::trouble() === null)] : []),
        ];
    }

    private function check(Closure $probe): string
    {
        try {
            return $probe() ? 'ok' : 'failed';
        } catch (Throwable $e) {
            report($e);

            return 'failed';
        }
    }
}
