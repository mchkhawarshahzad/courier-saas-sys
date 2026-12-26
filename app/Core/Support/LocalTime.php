<?php

namespace App\Core\Support;

use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;

class LocalTime
{
    public static function timezone(): string
    {
        return app(TenantContext::class)->tenant()->timezone ?? 'UTC';
    }

    public static function format(?CarbonInterface $time, string $format): string
    {
        return $time === null ? '–' : $time->copy()->setTimezone(self::timezone())->translatedFormat($format);
    }

    /** A <time> element in the viewer's company time zone. */
    public static function html(?CarbonInterface $time, string $format = 'j M Y, H:i', string $empty = '–'): string
    {
        if ($time === null) {
            return e($empty);
        }

        $local = $time->copy()->setTimezone(self::timezone());

        return sprintf('<time datetime="%s" title="%s">%s</time>', $time->toIso8601String(), e($local->translatedFormat('j F Y, H:i:s T')), e($local->translatedFormat($format)));
    }
}
