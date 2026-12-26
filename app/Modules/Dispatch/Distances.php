<?php

namespace App\Modules\Dispatch;

use App\Core\Http\PublicAddress;
use App\Modules\Dispatch\Models\DeliverySettings;
use Throwable;

/** Minutes and kilometres between places: from the routing server of the company, or measured in a straight line. */
class Distances
{
    /** A road is longer than the straight line, by about this much in towns. */
    private const DETOUR = 1.3;

    /** Minutes to a place that is not on the map. */
    public const UNKNOWN = 10.0;

    public ?string $problem = null;

    public string $source = 'straight';

    /**
     * @param  list<array{0: float, 1: float}|null>  $points
     * @return array{0: list<list<float>>, 1: list<list<float>>} minutes and km from each point to each other
     */
    public function table(array $points, DeliverySettings $settings): array
    {
        [$minutes, $km] = $this->straight($points, $settings);
        $known = array_keys(array_filter($points));

        if ($settings->router_url === null || count($known) < 2) {
            return [$minutes, $km];
        }

        $answer = $this->ask($settings->router_url, 'table', $points, $known, 'annotations=duration,distance');

        if ($answer !== null) {
            foreach ($known as $a => $i) {
                foreach ($known as $b => $j) {
                    if (isset($answer['durations'][$a][$b], $answer['distances'][$a][$b])) {
                        [$minutes[$i][$j], $km[$i][$j]] = [$answer['durations'][$a][$b] / 60, $answer['distances'][$a][$b] / 1000];
                    }
                }
            }
        }

        return [$minutes, $km];
    }

    /**
     * Only from each point to the next.
     *
     * @param  list<array{0: float, 1: float}|null>  $points
     * @return array{0: list<float>, 1: list<float>}
     */
    public function legs(array $points, DeliverySettings $settings): array
    {
        [$minutes, $km] = [[], []];

        for ($i = 1; $i < count($points); $i++) {
            [$minutes[], $km[]] = $this->leg($points[$i - 1], $points[$i], $settings);
        }

        $known = array_keys(array_filter($points));
        $answer = $settings->router_url !== null && count($known) > 1 ? $this->ask($settings->router_url, 'route', $points, $known, 'overview=false') : null;

        foreach ($answer['routes'][0]['legs'] ?? [] as $n => $leg) {
            // A place that is not on the map lies between: that way stays a guess.
            if (isset($known[$n + 1]) && $known[$n + 1] === $known[$n] + 1) {
                [$minutes[$known[$n]], $km[$known[$n]]] = [$leg['duration'] / 60, $leg['distance'] / 1000];
            }
        }

        return [$minutes, $km];
    }

    /**
     * @param  list<array{0: float, 1: float}|null>  $points
     * @return array{0: list<list<float>>, 1: list<list<float>>}
     */
    private function straight(array $points, DeliverySettings $settings): array
    {
        [$minutes, $km] = [[], []];

        foreach ($points as $i => $a) {
            foreach ($points as $j => $b) {
                [$minutes[$i][$j], $km[$i][$j]] = $i === $j ? [0.0, 0.0] : $this->leg($a, $b, $settings);
            }
        }

        return [$minutes, $km];
    }

    /**
     * @param  array{0: float, 1: float}|null  $a
     * @param  array{0: float, 1: float}|null  $b
     * @return array{0: float, 1: float}
     */
    private function leg(?array $a, ?array $b, DeliverySettings $settings): array
    {
        if ($a === null || $b === null) {
            return [self::UNKNOWN, 0.0];
        }

        $km = Geo::km($a, $b) * self::DETOUR;

        return [$km / max(1, $settings->speed_kmh) * 60, $km];
    }

    /**
     * @param  list<array{0: float, 1: float}|null>  $points
     * @param  list<int>  $known
     * @return array<string, mixed>|null
     */
    private function ask(string $server, string $what, array $points, array $known, string $query): ?array
    {
        [$this->source, $this->problem] = ['straight', null];
        $path = implode(';', array_map(fn ($i) => sprintf('%.6F,%.6F', $points[$i][1], $points[$i][0]), $known));
        $url = rtrim($server, '/')."/{$what}/v1/driving/{$path}?{$query}";

        try {
            $response = PublicAddress::http($url, 8)->acceptJson()->get($url);
        } catch (Throwable) {
            $this->problem = __('The routing server did not answer.');

            return null;
        }

        if (! $response->successful() || $response->json('code') !== 'Ok') {
            $this->problem = __('The routing server refused: :answer', ['answer' => mb_substr((string) ($response->json('message') ?? $response->json('code') ?? $response->status()), 0, 150)]);

            return null;
        }

        $this->source = 'road';

        return $response->json();
    }
}
