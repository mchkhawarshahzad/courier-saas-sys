<?php

namespace App\Core\Support;

/** Keeps text readable on whatever brand colour a company chooses. */
class BrandColor
{
    /** Strength of the selected-item tint in resources/css/_shell.scss. */
    private const TINT = 0.12;

    public static function isValid(?string $hex): bool
    {
        return is_string($hex) && preg_match('/^#[0-9a-fA-F]{6}$/D', $hex) === 1;
    }

    /** The text colour for $hex. Black or white always reaches 4.5:1; the softer near-black is used where it does too. */
    public static function ink(string $hex): string
    {
        return match (true) {
            self::contrast('#ffffff', $hex) >= 4.5 => '#ffffff',
            self::contrast('#101820', $hex) >= 4.5 => '#101820',
            default => '#000000',
        };
    }

    public static function contrast(string $a, string $b): float
    {
        [$high, $low] = [max(self::luminance($a), self::luminance($b)), min(self::luminance($a), self::luminance($b))];

        return ($high + 0.05) / ($low + 0.05);
    }

    /** "15, 76, 92": the form Bootstrap's rgba() variables need. */
    public static function rgb(string $hex): string
    {
        return implode(', ', self::channels($hex));
    }

    /**
     * Moves the colour toward white or black until it has 4.5:1 contrast on
     * $surface, and on $surface tinted with the colour itself (selected items).
     */
    public static function readableOn(string $hex, string $surface): string
    {
        $target = self::luminance($surface) > 0.5 ? 0 : 255;
        $channels = self::channels($hex);

        for ($step = 0; $step <= 20; $step++) {
            $candidate = self::mix($channels, [$target, $target, $target], $step / 20);
            $tinted = self::mix(self::channels($surface), self::channels($candidate), self::TINT);

            if (min(self::contrast($candidate, $surface), self::contrast($candidate, $tinted)) >= 4.5) {
                return $candidate;
            }
        }

        return $target === 0 ? '#000000' : '#ffffff';
    }

    /**
     * @param  array{int, int, int}  $from
     * @param  array{int, int, int}  $to
     */
    private static function mix(array $from, array $to, float $share): string
    {
        return sprintf('#%02x%02x%02x', ...array_map(fn (int $a, int $b) => (int) round($a + ($b - $a) * $share), $from, $to));
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function (int $c) {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::channels($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @return array{int, int, int} */
    private static function channels(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }
}
