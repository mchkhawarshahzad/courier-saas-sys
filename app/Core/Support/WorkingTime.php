<?php

namespace App\Core\Support;

use Illuminate\Support\Carbon;

/** Counts only the time in which a company works. */
class WorkingTime
{
    /**
     * @param  array<string, array{0: string, 1: string}|null>|null  $hours  weekday => [open, close]; without any, every hour counts
     * @param  list<string>  $closed  days on which nobody works, as Y-m-d
     */
    public function __construct(private readonly string $zone, private readonly ?array $hours, private readonly array $closed) {}

    /** The moment when this many working minutes have passed. */
    public function add(Carbon $from, int $minutes): Carbon
    {
        $at = $from->copy()->setTimezone($this->zone);

        for ($day = 0; $day < 1500; $day++) {
            if ($window = $this->window($at)) {
                $start = $at->max($window[0]);
                $free = $start->lessThan($window[1]) ? (int) floor($start->diffInSeconds($window[1]) / 60) : 0;

                if ($free >= $minutes) {
                    return ($minutes === 0 ? $at : $start->copy()->addMinutes($minutes))->setTimezone('UTC');
                }

                $minutes -= $free;
            }

            $at = $at->copy()->addDay()->startOfDay();
        }

        return $at->setTimezone('UTC');
    }

    /** Working minutes between two moments. */
    public function between(Carbon $from, Carbon $to): int
    {
        $seconds = 0;
        $end = $to->copy()->setTimezone($this->zone);

        for ($at = $from->copy()->setTimezone($this->zone); $at->lessThan($end); $at = $at->copy()->addDay()->startOfDay()) {
            if ($window = $this->window($at)) {
                [$start, $stop] = [$at->max($window[0]), $end->min($window[1])];
                $seconds += $start->lessThan($stop) ? (int) $start->diffInSeconds($stop) : 0;
            }
        }

        return intdiv($seconds, 60);
    }

    /** @return array{0: Carbon, 1: Carbon}|null */
    private function window(Carbon $day): ?array
    {
        if (in_array($day->toDateString(), $this->closed, true)) {
            return null;
        }

        if ($this->hours === null) {
            return [$day->copy()->startOfDay(), $day->copy()->addDay()->startOfDay()];
        }

        $hours = $this->hours[strtolower($day->copy()->locale('en')->format('D'))] ?? null;

        return $hours ? [$day->copy()->setTimeFromTimeString($hours[0]), $day->copy()->setTimeFromTimeString($hours[1])] : null;
    }
}
