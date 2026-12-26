<?php

return [
    // Times of pages are counted in Redis and written down every five minutes.
    'times' => (bool) env('MONITOR_TIMES', env('CACHE_STORE') === 'redis'),

    // Queries that take longer than this are listed, in milliseconds: in a page, and in the background.
    'slow_query' => (int) env('MONITOR_SLOW_QUERY', 500),
    'slow_query_background' => (int) env('MONITOR_SLOW_QUERY_BACKGROUND', 5000),
];
