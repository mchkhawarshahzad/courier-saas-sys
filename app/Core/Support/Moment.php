<?php

namespace App\Core\Support;

use Closure;
use Illuminate\Support\Carbon;

/**
 * When the work in hand happened. That is now, except while an action is worked in
 * that a rider's phone kept until it had a connection again.
 */
class Moment
{
    private static ?Carbon $at = null;

    public static function now(): Carbon
    {
        return self::$at?->copy() ?? now();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function at(Carbon $time, Closure $work): mixed
    {
        $before = self::$at;
        self::$at = $time->min(now());

        try {
            return $work();
        } finally {
            self::$at = $before;
        }
    }
}
