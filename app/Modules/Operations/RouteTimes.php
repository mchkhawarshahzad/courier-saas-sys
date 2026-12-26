<?php

namespace App\Modules\Operations;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** How long pages take, by page and hour. Counted in Redis, so no request writes to the database for it. */
class RouteTimes
{
    public const LIMITS = [50, 100, 200, 400, 800, 1600, 3200];

    private const KEY = 'route-times';

    public function add(string $route, float $ms, bool $failed): void
    {
        $name = mb_substr($route, 0, 150).'|'.now()->format('Y-m-d H').'|';
        $pipe = $this->redis()->client()->multi(\Redis::PIPELINE);
        $pipe->hIncrBy(self::KEY, "{$name}requests", 1);
        $pipe->hIncrBy(self::KEY, "{$name}total_ms", (int) round($ms));

        if ($failed) {
            $pipe->hIncrBy(self::KEY, "{$name}failures", 1);
        }

        foreach (self::LIMITS as $limit) {
            if ($ms < $limit) {
                $pipe->hIncrBy(self::KEY, "{$name}under_{$limit}", 1);
                break;
            }
        }

        $pipe->exec();
    }

    /** Moves what was counted into the database. */
    public function store(): int
    {
        $redis = $this->redis();
        $taken = self::KEY.':taken';

        // What a run that stopped in the middle had taken comes first.
        if (! $redis->exists($taken)) {
            if (! $redis->exists(self::KEY)) {
                return 0;
            }

            $redis->rename(self::KEY, $taken);
        }

        $rows = [];

        foreach ($redis->hgetall($taken) as $field => $value) {
            [$route, $hour, $what] = explode('|', $field);
            $rows["{$route}|{$hour}"] ??= ['route' => $route, 'hour' => "{$hour}:00:00", 'requests' => 0, 'failures' => 0, 'total_ms' => 0, ...array_fill_keys(array_map(fn ($l) => "under_{$l}", self::LIMITS), 0)];
            $rows["{$route}|{$hour}"][$what] = (int) $value;
        }

        $columns = array_diff(array_keys(reset($rows) ?: []), ['route', 'hour']);
        DB::transaction(function () use ($rows, $columns) {
            foreach (array_chunk($rows, 200) as $part) {
                DB::table('route_hours')->upsert($part, ['route', 'hour'], array_combine($columns, array_map(fn ($c) => DB::raw("{$c} + VALUES({$c})"), $columns)));
            }
        });
        $redis->del($taken);

        return count($rows);
    }

    /**
     * @return list<array{route: string, requests: int, failures: int, average: int, p95: int|null}> the slowest first; p95 null means longer than the last limit
     */
    public function report(int $hours, int $limit = 25): array
    {
        $sums = implode(', ', array_map(fn ($c) => "SUM({$c}) AS {$c}", ['requests', 'failures', 'total_ms', ...array_map(fn ($l) => "under_{$l}", self::LIMITS)]));
        $rows = DB::table('route_hours')->where('hour', '>=', now()->subHours($hours))->groupBy('route')->selectRaw("route, {$sums}")->get()->map(function ($r) {
            $n = max(1, (int) $r->requests);
            $sum = 0;
            $p95 = null;

            foreach (self::LIMITS as $l) {
                $sum += (int) $r->{"under_{$l}"};

                if ($sum >= $n * 0.95) {
                    $p95 = $l;
                    break;
                }
            }

            return ['route' => (string) $r->route, 'requests' => (int) $r->requests, 'failures' => (int) $r->failures, 'average' => intdiv((int) $r->total_ms, $n), 'p95' => $p95];
        });

        return array_slice($rows->sortByDesc(fn ($r) => [$r['p95'] ?? PHP_INT_MAX, $r['average']])->values()->all(), 0, $limit);
    }

    private function redis(): Connection
    {
        return Redis::connection('cache');
    }
}
