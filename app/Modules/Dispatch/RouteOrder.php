<?php

namespace App\Modules\Dispatch;

/**
 * Finds a short order of doors. Being late weighs far more than driving further, and so does
 * reaching an urgent door after an ordinary one. Never returns an order that is worse than the given one.
 */
class RouteOrder
{
    private const LATE = 1000.0;

    private const URGENT = 200.0;

    /** Seconds for the search: a person waits for it. */
    private const LIMIT = 1.5;

    /** Up to so many doors, every order is tried. */
    private const FEW = 7;

    private float $until = 0;

    /**
     * @param  list<list<float>>  $minutes  between points; point 0 is the start, door d is point d + 1
     * @param  list<array{service: float, opens: float, closes: ?float, urgent: bool}>  $doors  times in minutes after the start
     */
    public function __construct(private readonly array $minutes, private readonly array $doors) {}

    /**
     * @param  list<int>  $given
     * @return list<int> the doors in their new order
     */
    public function find(array $given): array
    {
        $this->until = microtime(true) + self::LIMIT;
        if (count($given) <= self::FEW) {
            $best = $this->best($given);

            return $this->cost($given) <= $this->cost($best) + 1e-6 ? $given : $best;
        }

        $starts = [$given, $this->nearest(false), $this->nearest(true)];
        usort($starts, fn ($a, $b) => $this->cost($a) <=> $this->cost($b));
        $best = array_shift($starts);

        foreach ([$best, ...$starts] as $start) {
            $other = $this->improve($start);
            $best = $this->cost($other) < $this->cost($best) - 1e-6 ? $other : $best;
        }

        // Equal is not a reason to change what a person has arranged.
        return $this->cost($given) <= $this->cost($best) + 1e-6 ? $given : $best;
    }

    /**
     * @param  list<int>  $order
     * @return array{arrivals: list<float>, late: float, driving: float, end: float}
     */
    public function run(array $order): array
    {
        [$at, $clock, $late, $driving, $arrivals] = [0, 0.0, 0.0, 0.0, []];

        foreach ($order as $d) {
            $door = $this->doors[$d];
            $driving += $leg = $this->minutes[$at][$d + 1];
            // Too early means waiting at the door.
            $arrivals[] = $clock = max($clock + $leg, $door['opens']);
            $late += $door['closes'] === null ? 0 : max(0, $clock - $door['closes']);
            $clock += $door['service'];
            $at = $d + 1;
        }

        return ['arrivals' => $arrivals, 'late' => $late, 'driving' => $driving, 'end' => $clock];
    }

    /** @param  list<int>  $order */
    public function cost(array $order): float
    {
        $run = $this->run($order);
        [$urgent, $ordinary] = [0, 0];

        foreach ($order as $d) {
            $this->doors[$d]['urgent'] ? $urgent += $ordinary : $ordinary++;
        }

        // Waiting at a door costs little, so that it only decides between equal ways.
        return $run['driving'] + self::LATE * $run['late'] + self::URGENT * $urgent + .01 * $run['end'];
    }

    /**
     * @param  list<int>  $doors
     * @return list<int>
     */
    private function best(array $doors): array
    {
        [$best, $cost] = [$doors, $this->cost($doors)];
        $count = array_fill(0, count($doors), 0);

        // Heap's way through all orders: each differs from the one before by one swap.
        for ($i = 1; $i < count($doors);) {
            if ($count[$i] >= $i) {
                $count[$i++] = 0;

                continue;
            }

            $j = $i % 2 ? $count[$i] : 0;
            [$doors[$i], $doors[$j]] = [$doors[$j], $doors[$i]];
            $new = $this->cost($doors);

            if ($new < $cost - 1e-6) {
                [$best, $cost] = [$doors, $new];
            }

            $count[$i]++;
            $i = 1;
        }

        return $best;
    }

    /** @return list<int> always the nearest door next, or the nearest among those that close first */
    private function nearest(bool $windows): array
    {
        $left = array_keys($this->doors);
        [$order, $at] = [[], 0];

        while ($left !== []) {
            usort($left, fn ($a, $b) => [! $this->doors[$a]['urgent'], $windows ? $this->doors[$a]['closes'] ?? INF : 0, $this->minutes[$at][$a + 1], $a] <=> [! $this->doors[$b]['urgent'], $windows ? $this->doors[$b]['closes'] ?? INF : 0, $this->minutes[$at][$b + 1], $b]);
            $order[] = $next = array_shift($left);
            $at = $next + 1;
        }

        return $order;
    }

    /**
     * Turns parts round and moves up to three doors elsewhere, until nothing gets better.
     *
     * @param  list<int>  $order
     * @return list<int>
     */
    private function improve(array $order): array
    {
        $n = count($order);
        $cost = $this->cost($order);
        [$on, $back, $calm] = $this->sums($order);

        do {
            $better = false;

            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j <= $n; $j++) {
                    if (microtime(true) > $this->until) {
                        return $order;
                    }

                    foreach ($this->neighbours($order, $i, $j, $n, $on, $back, $calm) as $try) {
                        if (($new = $this->cost($try)) < $cost - 1e-6) {
                            [$order, $cost, $better] = [$try, $new, true];
                            [$on, $back, $calm] = $this->sums($order);

                            break;
                        }
                    }
                }
            }
        } while ($better);

        return $order;
    }

    /**
     * Doors i to j the other way round, and doors i to i + 2 moved to between j - 1 and j, or to before. While nothing
     * is late or out of turn, only a shorter way can be better, and that is known without counting it all.
     *
     * @param  list<int>  $order
     * @param  list<float>  $on
     * @param  list<float>  $back
     * @return iterable<list<int>>
     */
    private function neighbours(array $order, int $i, int $j, int $n, array $on, array $back, bool $calm): iterable
    {
        $m = $this->minutes;
        $point = fn (int $k) => $k < 0 ? 0 : $order[$k] + 1;
        $leg = fn (int $a, int $b) => $b >= $n ? 0.0 : $m[$point($a)][$point($b)];

        if ($j < $n) {
            $gain = $leg($i - 1, $i) + $leg($j, $j + 1) + ($on[$j] - $on[$i]) - $m[$point($i - 1)][$point($j)] - ($j + 1 < $n ? $m[$point($i)][$point($j + 1)] : 0) - ($back[$j] - $back[$i]);

            if (! $calm || $gain > 1e-6) {
                yield [...array_slice($order, 0, $i), ...array_reverse(array_slice($order, $i, $j - $i + 1)), ...array_slice($order, $j + 1)];
            }
        }

        foreach ([1, 2, 3] as $many) {
            $last = $i + $many - 1;

            // Later, to just before what is door j now; and the other way, doors after i to before i.
            if ($last < $j - 1) {
                $gain = $leg($i - 1, $i) + $leg($last, $last + 1) + $leg($j - 1, $j) - $leg($i - 1, $last + 1) - $m[$point($j - 1)][$point($i)] - ($j < $n ? $m[$point($last)][$point($j)] : 0);

                if (! $calm || $gain > 1e-6) {
                    yield [...array_slice($order, 0, $i), ...array_slice($order, $last + 1, $j - $last - 1), ...array_slice($order, $i, $many), ...array_slice($order, $j)];
                }
            }

            if ($j + $many <= $n) {
                $end = $j + $many - 1;
                $gain = $leg($i - 1, $i) + $leg($j - 1, $j) + $leg($end, $end + 1) - $m[$point($i - 1)][$point($j)] - $m[$point($end)][$point($i)] - ($end + 1 < $n ? $m[$point($j - 1)][$point($end + 1)] : 0);

                if (! $calm || $gain > 1e-6) {
                    yield [...array_slice($order, 0, $i), ...array_slice($order, $j, $many), ...array_slice($order, $i, $j - $i), ...array_slice($order, $end + 1)];
                }
            }
        }
    }

    /**
     * @param  list<int>  $order
     * @return array{0: list<float>, 1: list<float>, 2: bool} the way to each door from the first, the same way back, and whether nothing is late or out of turn
     */
    private function sums(array $order): array
    {
        [$on, $back] = [[0.0], [0.0]];

        for ($k = 1; $k < count($order); $k++) {
            $on[$k] = $on[$k - 1] + $this->minutes[$order[$k - 1] + 1][$order[$k] + 1];
            $back[$k] = $back[$k - 1] + $this->minutes[$order[$k] + 1][$order[$k - 1] + 1];
        }

        $run = $this->run($order);

        return [$on, $back, $run['late'] <= 0 && $this->cost($order) - $run['driving'] - .01 * $run['end'] < 1];
    }
}
