<?php

namespace App\Modules\Dispatch;

/** Plain geometry for zones and routes. Points are [latitude, longitude]. */
class Geo
{
    /**
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     */
    public static function km(array $a, array $b): float
    {
        [$lat1, $lng1, $lat2, $lng2] = array_map(deg2rad(...), [$a[0], $a[1], $b[0], $b[1]]);
        $h = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(($lng2 - $lng1) / 2) ** 2;

        return 12742 * asin(min(1, sqrt($h)));
    }

    /**
     * Whether a point lies in a drawn area, by counting how often a line from it crosses the border.
     *
     * @param  array{0: float, 1: float}  $point
     * @param  list<array{0: float, 1: float}>  $polygon
     */
    public static function inside(array $point, array $polygon): bool
    {
        $inside = false;

        for ($i = 0, $j = count($polygon) - 1; $i < count($polygon); $j = $i++) {
            [$y1, $x1] = $polygon[$i];
            [$y2, $x2] = $polygon[$j];

            if (($y1 > $point[0]) !== ($y2 > $point[0]) && $point[1] < ($x2 - $x1) * ($point[0] - $y1) / ($y2 - $y1) + $x1) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /**
     * Rules for a position sent by a browser.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180']];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string}|null
     */
    public static function position(array $data): ?array
    {
        return isset($data['latitude'], $data['longitude']) ? [(string) $data['latitude'], (string) $data['longitude']] : null;
    }
}
