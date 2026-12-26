<?php

return [
    // Read by Laravel's TrustProxies. Empty means no proxy is trusted; "*" means whoever connects is.
    'proxies' => array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))),
];
