<?php

namespace App\Modules\Website;

use App\Modules\Branches\Models\Branch;
use Illuminate\Support\Collection;

/** Draws the branch network from real coordinates, so the picture belongs to this company alone. */
class NetworkMap
{
    public const WIDTH = 800;

    public const HEIGHT = 520;

    /**
     * @param  Collection<int, Branch>  $branches
     * @return array{nodes: list<array{x: float, y: float, city: string, hub: bool, label: array{float, float, string}}>, lines: list<string>}|null null when there is too little to draw
     */
    public static function draw(Collection $branches): ?array
    {
        $placed = $branches->filter(fn (Branch $b) => $b->latitude !== null && $b->longitude !== null)->unique('city')->take(40)->values();

        if ($placed->count() < 3) {
            return null;
        }

        $lat = $placed->map(fn (Branch $b) => (float) $b->latitude);
        $lng = $placed->map(fn (Branch $b) => (float) $b->longitude);
        $shrink = cos(deg2rad($lat->avg()));
        $margin = 70;
        $scale = min((self::WIDTH - 2 * $margin) / max(($lng->max() - $lng->min()) * $shrink, .01), (self::HEIGHT - 2 * $margin) / max($lat->max() - $lat->min(), .01));
        $middle = [($lng->max() + $lng->min()) / 2, ($lat->max() + $lat->min()) / 2];
        $nodes = $placed->map(fn (Branch $b) => [
            'x' => round(self::WIDTH / 2 + ((float) $b->longitude - $middle[0]) * $shrink * $scale, 1),
            'y' => round(self::HEIGHT / 2 - ((float) $b->latitude - $middle[1]) * $scale, 1),
            'city' => $b->city, 'hub' => $b->parent_id === null,
        ])->all();
        $far = fn (int $a, int $b) => hypot($nodes[$a]['x'] - $nodes[$b]['x'], $nodes[$a]['y'] - $nodes[$b]['y']);
        $pairs = [];

        // Each place is joined to its two nearest; enough to read as a network.
        foreach (array_keys($nodes) as $i) {
            foreach (collect($nodes)->keys()->reject(fn ($j) => $j === $i)->sortBy(fn ($j) => $far($i, $j))->take(2) as $j) {
                $pairs[min($i, $j).'-'.max($i, $j)] = [min($i, $j), max($i, $j)];
            }
        }

        return ['nodes' => self::label($nodes), 'lines' => array_values(array_map(function ($pair) use ($nodes) {
            [$a, $b] = [$nodes[$pair[0]], $nodes[$pair[1]]];
            $bend = [($a['x'] + $b['x']) / 2 + ($b['y'] - $a['y']) * .12, ($a['y'] + $b['y']) / 2 - ($b['x'] - $a['x']) * .12];

            return sprintf('M%.1F %.1FQ%.1F %.1F %.1F %.1F', $a['x'], $a['y'], $bend[0], $bend[1], $b['x'], $b['y']);
        }, $pairs))];
    }

    /**
     * Puts each name above, right, left or below its point, wherever it covers no other name or point.
     *
     * @param  list<array{x: float, y: float, city: string, hub: bool}>  $nodes
     * @return list<array{x: float, y: float, city: string, hub: bool, label: array{float, float, string}}>
     */
    private static function label(array $nodes): array
    {
        $taken = array_map(fn ($n) => [$n['x'] - 8, $n['y'] - 8, $n['x'] + 8, $n['y'] + 8], $nodes);

        return array_map(function ($n) use (&$taken) {
            $wide = mb_strlen($n['city']) * 9.5;
            $spots = [
                [[$n['x'], $n['y'] - 14, 'middle'], $n['x'] - $wide / 2], [[$n['x'] + 14, $n['y'] + 6, 'start'], $n['x'] + 14],
                [[$n['x'] - 14, $n['y'] + 6, 'end'], $n['x'] - 14 - $wide], [[$n['x'], $n['y'] + 26, 'middle'], $n['x'] - $wide / 2],
            ];
            $best = null;

            foreach ($spots as [$spot, $left]) {
                $box = [$left, $spot[1] - 15, $left + $wide, $spot[1] + 3];
                $hits = count(array_filter($taken, fn ($t) => $box[0] < $t[2] && $t[0] < $box[2] && $box[1] < $t[3] && $t[1] < $box[3])) + ($box[0] < 0 || $box[2] > self::WIDTH ? 1 : 0);

                if ($best === null || $hits < $best[0]) {
                    $best = [$hits, $spot, $box];
                }
            }

            $taken[] = $best[2];

            return [...$n, 'label' => $best[1]];
        }, $nodes);
    }
}
