<?php

namespace App\Modules\Website;

/**
 * Pages every courier website has. Their address is fixed, because tools and
 * links depend on it; their words belong to the company. "tool" marks a page
 * with a working form or list on it, "required" one that cannot be hidden.
 */
class PageKinds
{
    /** @return array<string, array{slug: string, title: string, tool: bool, required: bool, switch: ?string}> */
    public static function all(): array
    {
        $kind = fn (string $slug, string $title, bool $tool = false, bool $required = false, ?string $switch = null) => compact('slug', 'title', 'tool', 'required', 'switch');

        return [
            'home' => $kind('', 'Home', false, true),
            'about' => $kind('about', 'About us'),
            'services' => $kind('services', 'Services'),
            'track' => $kind('track', 'Track a shipment', true, true),
            'book' => $kind('book', 'Book a shipment', true, true, 'booking'),
            'rates' => $kind('rates', 'Rate calculator', true, true, 'rates'),
            'domestic' => $kind('domestic-shipping', 'Domestic shipping'),
            'international' => $kind('international-shipping', 'International shipping'),
            'cod' => $kind('cash-on-delivery', 'Cash on delivery'),
            'ecommerce' => $kind('ecommerce-shipping', 'E-commerce shipping'),
            'branches' => $kind('branches', 'Find a branch', true),
            'contact' => $kind('contact', 'Contact us', true, true),
            'faq' => $kind('faq', 'Frequently asked questions', true),
            'support' => $kind('support', 'Customer support'),
            'terms' => $kind('terms', 'Terms and conditions'),
            'privacy' => $kind('privacy', 'Privacy policy'),
            'prohibited' => $kind('prohibited-items', 'Prohibited items'),
            'merchants' => $kind('merchants', 'Open a merchant account', true, true, 'merchant_signup'),
            'customer-login' => $kind('customer-login', 'Customer sign-in', true, true),
            'merchant-login' => $kind('merchant-login', 'Merchant sign-in', true, true),
        ];
    }

    public static function isRequired(?string $kind): bool
    {
        return $kind !== null && self::all()[$kind]['required'];
    }

    /** Addresses a company cannot give to a page of its own. */
    public static function isReserved(string $slug): bool
    {
        return in_array($slug, ['app', 'account', 'merchant', 'brand', 'media', 'build', 'storage', 'up', 'api', 'sitemap', 'robots', 'favicon', ...array_column(self::all(), 'slug'), ...array_keys(config('platform.site_locales'))], true);
    }
}
