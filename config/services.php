<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Push messages to the rider app: the path of the service account file of the
    | Firebase project. Empty means that nothing is sent; the app then asks by itself.
    */
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
    ],

    // Addresses that companies and merchants enter must be public. Only for trying things out on one computer.
    'outbound' => ['allow_private' => env('OUTBOUND_ALLOW_PRIVATE', false)],

    // Card payments of companies to the platform. The account itself is entered in the admin panel.
    'stripe' => ['url' => env('STRIPE_API_URL', 'https://api.stripe.com')],

    // The keys browsers use to recognise our push messages: php artisan webpush:keys
    'webpush' => ['public' => env('WEBPUSH_PUBLIC_KEY'), 'private' => env('WEBPUSH_PRIVATE_KEY')],

    // Shopify supports each version for a year.
    'shopify' => ['version' => env('SHOPIFY_API_VERSION', '2026-10')],

    'whatsapp' => ['version' => env('WHATSAPP_API_VERSION', 'v26.0')],
];
