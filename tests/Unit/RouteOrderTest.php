<?php

namespace Tests\Unit;

use App\Modules\Dispatch\RouteOrder;
use PHPUnit\Framework\TestCase;

class RouteOrderTest extends TestCase
{
    /** @param  list<array{0: float, 1: float}>  $points */
    private function table(array $points): array
    {
        return array_map(fn ($a) => array_map(fn ($b) => hypot($a[0] - $b[0], $a[1] - $b[1]), $points), $points);
    }

    private function door(?float $closes = null, float $opens = 0, bool $urgent = false): array
    {
        return ['service' => 5.0, 'opens' => $opens, 'closes' => $closes, 'urgent' => $urgent];
    }

    public function test_it_finds_the_best_order_of_a_few_doors(): void
    {
        mt_srand(7);

        for ($round = 0; $round < 40; $round++) {
            $points = array_map(fn () => [mt_rand(0, 60), mt_rand(0, 60)], range(0, 6));
            $doors = array_map(fn ($i) => $this->door($i % 2 ? (float) mt_rand(60, 200) : null, urgent: $i === 4), range(0, 5));
            $order = new RouteOrder($this->table($points), $doors);
            $found = $order->find(range(0, 5));
            $this->assertEqualsCanonicalizing(range(0, 5), $found);
            $best = INF;

            foreach ($this->all(range(0, 5)) as $other) {
                $best = min($best, $order->cost($other));
            }

            $this->assertLessThanOrEqual($best + 1e-5, $order->cost($found), "Round {$round}");
        }
    }

    public function test_it_is_never_longer_than_the_order_it_replaces_and_quick_for_a_full_run(): void
    {
        mt_srand(3);
        $points = array_map(fn () => [mt_rand(0, 100), mt_rand(0, 100)], range(0, 60));
        $order = new RouteOrder($this->table($points), array_fill(0, 60, $this->door()));
        $given = range(0, 59);
        $from = microtime(true);

        for ($i = 0; $i < 3; $i++) {
            $found = $order->find($given);
            $this->assertLessThanOrEqual($order->run($given)['driving'], $order->run($found)['driving']);
            shuffle($given);
        }

        $this->assertLessThan(6, microtime(true) - $from);
        $this->assertSame($found, $order->find($found), 'A good order stays as it is.');
        // Random points: a good way is about 0.7 × √(doors × area).
        $this->assertLessThan(700, $order->run($found)['driving']);
    }

    public function test_windows_and_urgent_doors_come_before_a_short_way(): void
    {
        $points = [[0, 0], [10, 0], [20, 0], [30, 0]];
        $order = fn (array $doors) => (new RouteOrder($this->table($points), $doors))->find([0, 1, 2]);
        $this->assertSame([0, 1, 2], $order([$this->door(), $this->door(), $this->door()]));
        $this->assertSame(2, $order([$this->door(), $this->door(), $this->door(32)])[0]);
        $this->assertSame(1, $order([$this->door(), $this->door(urgent: true), $this->door()])[0]);
        // Too early at the door means waiting, and the way goes on later.
        $run = (new RouteOrder($this->table($points), [$this->door(opens: 60), $this->door(), $this->door()]))->run([0, 1, 2]);
        $this->assertSame([60.0, 75.0, 90.0, 95.0], [...$run['arrivals'], $run['end']]);
    }

    private function all(array $items): iterable
    {
        if (count($items) < 2) {
            yield $items;

            return;
        }

        foreach ($items as $i => $first) {
            foreach ($this->all(array_values(array_diff_key($items, [$i => 1]))) as $rest) {
                yield [$first, ...$rest];
            }
        }
    }
}
