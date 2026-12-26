<?php

return [

    /*
    | The product name shown before a platform admin sets one in Settings.
    */
    'name' => env('APP_NAME', 'Courier SaaS'),

    /*
    | Host names. The product site lives on the central domain, the super admin
    | panel on its own subdomain, and each courier company on {slug}.{central}.
    */
    'central_domain' => env('CENTRAL_DOMAIN', 'courier.localhost'),
    'admin_subdomain' => env('ADMIN_SUBDOMAIN', 'admin'),

    /*
    | Subdomains a company cannot register. The admin subdomain is always added.
    */
    'reserved_slugs' => [
        'www', 'app', 'api', 'mail', 'smtp', 'imap', 'ftp', 'cdn', 'assets', 'static', 'media',
        'status', 'support', 'help', 'docs', 'blog', 'billing', 'login', 'signup', 'register',
        'dashboard', 'platform', 'root', 'system', 'test', 'staging', 'dev', 'demo', 'ns1', 'ns2',
        'webhook', 'webhooks', 'ws', 'track', 'tracking', 'merchant', 'rider',
    ],

    'currencies' => [
        'AED', 'AUD', 'BDT', 'BHD', 'BRL', 'CAD', 'CHF', 'CNY', 'DKK', 'EGP', 'EUR', 'GBP', 'GHS',
        'HKD', 'IDR', 'INR', 'JOD', 'JPY', 'KES', 'KWD', 'LKR', 'MAD', 'MXN', 'MYR', 'NGN', 'NOK',
        'NPR', 'NZD', 'OMR', 'PHP', 'PKR', 'PLN', 'QAR', 'SAR', 'SEK', 'SGD', 'THB', 'TRY', 'TZS',
        'UGX', 'USD', 'VND', 'ZAR',
    ],

    /*
    | Languages with a finished translation. A language is listed only when its
    | files exist in lang/, so tenants are never offered one that does nothing.
    */
    'locales' => [
        'en' => 'English',
    ],

    /*
    | Languages of the public website, tracking, customer account and merchant
    | portal. Each needs lang/{code}.json, which a test keeps complete.
    */
    'site_locales' => [
        'en' => ['name' => 'English', 'dir' => 'ltr'],
        'ar' => ['name' => 'العربية', 'dir' => 'rtl'],
        'ur' => ['name' => 'اردو', 'dir' => 'rtl'],
    ],

    /*
    | Public IP addresses of this installation, comma separated. A custom domain
    | must point to one of them. Empty means: those of the central domain.
    */
    'server_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('SERVER_IPS', ''))))),

    /*
    | Map pictures for the branch finder. The default suits light use; a busy
    | installation needs its own tile server or provider.
    */
    'map_tiles' => env('MAP_TILES', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),

    /*
    | Live updates. The web server passes this path to Reverb. During development, without
    | a web server in front, set LIVE_PORT to the port of Reverb and LIVE_PATH to nothing.
    */
    'live' => ['path' => env('LIVE_PATH', '/live'), 'port' => env('LIVE_PORT')],

    /*
    | The rider app. Phones with an older version than this are asked to update.
    */
    'rider_app' => ['min_version' => env('RIDER_APP_MIN_VERSION', '1.0.0')],

    'invite_expires_hours' => 72,
    'reset_expires_minutes' => 60,

    /*
    | Choices offered when platform staff request access to a tenant's panel.
    */
    'support_access_minutes' => [30, 60, 240, 480],

    /*
    | Days before a trial or period ends on which owners are reminded.
    */
    'renewal_reminder_days' => [7, 3, 1],
];
