<?php

namespace App\Modules\Website\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Regions;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Website\Site;
use App\Modules\Website\SitePages;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;

/** The rate calculator. A plain form, so a price can be linked to and works without scripts. */
class QuoteController
{
    public function __invoke(Request $request, SitePages $pages, Site $site, ShipmentBooker $booker, BookingCatalogue $catalogue): View
    {
        $country = $site->tenant()->country;
        $input = ['from_country' => $country, 'to_country' => $country, ...array_filter($request->only(['from_country', 'from_city', 'to_country', 'to_city', 'weight', 'length', 'width', 'height']), is_string(...))];
        $rules = BookingRules::rules();
        $contact = BookingRules::contact();
        $asked = isset($input['weight']);
        $validator = Validator::make($input, [
            'from_country' => $contact['country'], 'to_country' => $contact['country'],
            'from_city' => ['nullable', 'string', 'max:120'], 'to_city' => ['nullable', 'string', 'max:120'],
            'weight' => $rules['pieces.*.weight'],
            ...collect(['length', 'width', 'height'])->mapWithKeys(fn ($k) => [$k => ['nullable', 'string', $rules['pieces.*.length'][2], 'required_with:'.implode(',', array_diff(['length', 'width', 'height'], [$k]))]])->all(),
        ], ['regex' => __('Enter a number such as 2.5.'), 'required_with' => __('Give length, width and height, or none.')], [
            'weight' => __('weight'), 'from_country' => __('country'), 'to_country' => __('country'),
        ]);
        $offers = [];

        if ($asked && $validator->passes()) {
            foreach ($catalogue->services as $service) {
                try {
                    $offers[] = [$service, $booker->quote([
                        'service' => $service->ulid, 'sender' => ['country' => $input['from_country']], 'receiver' => ['country' => $input['to_country']],
                        'pieces' => [array_map(fn ($v) => $v ?: null, ['length' => $input['length'] ?? null, 'width' => $input['width'] ?? null, 'height' => $input['height'] ?? null]) + ['weight' => $input['weight']]],
                    ], Booker::visitor(''), $catalogue)];
                } catch (DomainRuleViolation) {
                    // Not offered on this route, or no price for this weight.
                }
            }

            usort($offers, fn ($a, $b) => $a[1]->total->minus($b[1]->total)->isNegative() ? -1 : 1);
        }

        return $pages->standard('rates', [
            'input' => $input, 'asked' => $asked, 'offers' => $offers, 'countries' => self::countries($country),
            'problems' => $asked ? $validator->errors() : new MessageBag,
            'canBook' => $site->settings()->offers('booking') && $catalogue->acceptsOnline(),
        ]);
    }

    /** @return array<string, string> */
    public static function countries(string $first): array
    {
        $all = Regions::countries();

        return [$first => $all[$first] ?? $first] + $all;
    }
}
