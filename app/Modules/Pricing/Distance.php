<?php

namespace App\Modules\Pricing;

use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Geo;
use App\Modules\Shipments\Models\Shipment;

/** Kilometres in a straight line, for prices that depend on the distance. */
class Distance
{
    /**
     * @param  array{0: float|string|null, 1: float|string|null}|null  $receiver  its position when known, otherwise the branch that delivers
     */
    public static function between(?Branch $from, ?Branch $to, ?array $receiver = null): ?string
    {
        $end = isset($receiver[0], $receiver[1]) ? $receiver : [$to?->latitude, $to?->longitude];

        if ($from === null || $from->latitude === null || $from->longitude === null || $end[0] === null || $end[1] === null) {
            return null;
        }

        return number_format(Geo::km([(float) $from->latitude, (float) $from->longitude], [(float) $end[0], (float) $end[1]]), 2, '.', '');
    }

    /** The route of a shipment that is already booked. */
    public static function route(Shipment $s): Route
    {
        $side = fn (string $p) => ['country' => $s->getAttribute("{$p}_country"), 'city' => $s->getAttribute("{$p}_city"), 'postal_code' => $s->getAttribute("{$p}_postal_code")];

        return new Route($side('sender'), $side('receiver'), self::between($s->origin, $s->destination, [$s->receiver_latitude, $s->receiver_longitude]));
    }
}
