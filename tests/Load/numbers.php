<?php

/*
 * Picks random shipments of a database that fill.php has filled, for track.mjs: one "host number" on each line.
 *
 *   DB_DATABASE=courier_load php tests/Load/numbers.php 5000 > numbers.txt
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();

$max = (int) DB::table('shipments')->max('id');
$hosts = DB::table('tenants')->where('status', 'active')->pluck('slug', 'id')->map(fn (string $slug) => "{$slug}.".config('platform.central_domain'));

for ($left = (int) ($argv[1] ?? 1000); $left > 0;) {
    $row = DB::table('shipments')->where('id', random_int(1_000_000, $max))->first(['tenant_id', 'tracking_no']);

    if ($row && isset($hosts[$row->tenant_id])) {
        echo "{$hosts[$row->tenant_id]} {$row->tracking_no}\n";
        $left--;
    }
}
