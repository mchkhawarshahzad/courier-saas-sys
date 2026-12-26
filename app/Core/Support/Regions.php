<?php

namespace App\Core\Support;

use Collator;
use ResourceBundle;

/** Reference lists from the ICU data that ships with PHP's intl extension. */
class Regions
{
    /** @return array<string, string> ISO 3166 code => name */
    public static function countries(): array
    {
        static $names = [];
        $locale = app()->getLocale();

        if (! isset($names[$locale])) {
            $countries = [];
            $local = ResourceBundle::create($locale, 'ICUDATA-region')?->get('Countries');
            // Exceptional reservations and groupings that ICU lists beside real countries.
            $skip = ['AC', 'CP', 'CQ', 'DG', 'EA', 'EU', 'EZ', 'IC', 'QO', 'TA', 'UN', 'XA', 'XB', 'ZZ'];

            foreach (ResourceBundle::create('en', 'ICUDATA-region')->get('Countries') as $code => $name) {
                if (is_string($code) && preg_match('/^[A-Z]{2}$/', $code) && ! in_array($code, $skip, true)) {
                    $countries[$code] = $local?->get($code) ?? $name;
                }
            }

            $locale === 'en' ? asort($countries) : (new Collator($locale))->asort($countries);
            $names[$locale] = $countries;
        }

        return $names[$locale];
    }

    /** @return array<string, string> ISO 4217 code => "CODE – name" */
    public static function currencies(): array
    {
        $names = ResourceBundle::create('en', 'ICUDATA-curr')->get('Currencies');
        $list = [];

        foreach (config('platform.currencies') as $code) {
            $list[$code] = $code.' – '.($names->get($code)?->get(1) ?? $code);
        }

        return $list;
    }

    /** @return list<string> */
    public static function timezones(): array
    {
        return timezone_identifiers_list();
    }
}
