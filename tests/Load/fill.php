<?php

/*
 * Fills a database with millions of shipments for the load test. It copies the demo shipments over and over, so routes,
 * statuses and texts stay realistic. Never run it against a database you need.
 *
 *   DB_DATABASE=courier_load php artisan migrate:fresh --force
 *   DB_DATABASE=courier_load php artisan db:seed --class=DemoSeeder
 *   DB_DATABASE=courier_load php tests/Load/fill.php 10000000
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();

$wanted = (int) ($argv[1] ?? 0);
$database = DB::getDatabaseName();

if ($wanted < 1 || ! str_ends_with($database, '_load')) {
    exit("Give a number, and a database whose name ends in _load.\n");
}

foreach (['SET foreign_key_checks = 0', 'SET unique_checks = 0', 'SET sql_log_bin = 0'] as $statement) {
    DB::statement($statement);
}

DB::statement('CREATE TABLE IF NOT EXISTS load_templates (idx INT PRIMARY KEY, id BIGINT UNSIGNED NOT NULL, first_event BIGINT UNSIGNED NOT NULL, last_event BIGINT UNSIGNED NOT NULL)');
DB::statement('CREATE TABLE IF NOT EXISTS load_numbers (n INT PRIMARY KEY)');

if (! DB::table('load_templates')->exists()) {
    DB::statement('INSERT INTO load_templates SELECT ROW_NUMBER() OVER (ORDER BY s.id) - 1, s.id, MIN(e.id), MAX(e.id) FROM shipments s JOIN shipment_events e ON e.shipment_id = s.id GROUP BY s.id');
    DB::table('load_numbers')->insert(array_map(fn ($n) => ['n' => $n], range(0, 499)));
}

$templates = DB::table('load_templates')->count();
$rounds = (int) ceil($wanted / $templates);
// Parcels of two years ago are not under way any more. Without this, a third of all would be open.
$old = fn (string $id, string $then, string $else) => "IF(MOD({$id}, 730) > 45 AND x.closed_at IS NULL, {$then}, {$else})";
$columns = function (string $table, array $changed) use ($database): array {
    $names = array_map(fn ($c) => $c->COLUMN_NAME, DB::select("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION", [$database, $table]));
    $names = array_values(array_filter($names, fn ($n) => ! array_key_exists($n, $changed) || $changed[$n] !== null));

    return [implode(', ', $names), implode(', ', array_map(fn ($n) => $changed[$n] ?? "x.{$n}", $names))];
};

$start = 1_000_000;
$round = (int) DB::scalar("SELECT COALESCE(MAX(id) - {$start}, -1) FROM shipments WHERE id >= {$start}");
$round = intdiv($round + 1, $templates);
$id = "{$start} + (? + n.n) * {$templates} + t.idx";
$spread = "INTERVAL MOD({$id}, 730) DAY";
[$to, $from] = $columns('shipments', [
    'id' => $id, 'ulid' => "CONCAT('01', LPAD({$id}, 24, '0'))", 'tracking_no' => "CONCAT('LD', LPAD({$id}, 10, '0'))", 'awb_no' => "CONCAT('AW', LPAD({$id}, 10, '0'))",
    'parent_id' => 'NULL', 'relation' => 'NULL', 'created_at' => "x.created_at - {$spread}", 'updated_at' => "x.updated_at - {$spread}", 'status_changed_at' => "x.status_changed_at - {$spread}",
    'delivered_at' => $old($id, "x.created_at + INTERVAL 3 DAY - {$spread}", "x.delivered_at - {$spread}"), 'closed_at' => $old($id, "x.created_at + INTERVAL 3 DAY - {$spread}", "x.closed_at - {$spread}"),
    'status' => $old($id, "'delivered'", 'x.status'), 'category' => $old($id, "'delivered'", 'x.category'), 'expected_delivery_at' => "x.expected_delivery_at - {$spread}",
]);
[$eventTo, $eventFrom] = $columns('shipment_events', ['id' => null, 'shipment_id' => $id, 'operation_id' => "CONCAT('load-', LPAD({$id}, 14, '0'), '-', x.id)", 'occurred_at' => "x.occurred_at - {$spread}", 'created_at' => "x.created_at - {$spread}"]);
[$pieceTo, $pieceFrom] = $columns('shipment_pieces', ['id' => null, 'shipment_id' => $id, 'barcode' => "CONCAT('LD', LPAD({$id}, 10, '0'), '-', x.piece_no)"]);
$insert = function (string $sql) use (&$round) {
    DB::insert($sql, array_fill(0, substr_count($sql, '?'), $round));
};
$began = microtime(true);

for (; $round < $rounds; $round += 500) {
    DB::transaction(function () use ($insert, $to, $from, $eventTo, $eventFrom, $pieceTo, $pieceFrom, $id) {
        $insert("INSERT INTO shipments ({$to}) SELECT {$from} FROM load_numbers n CROSS JOIN load_templates t JOIN shipments x ON x.id = t.id ORDER BY {$id}");
        $insert("INSERT INTO shipment_events ({$eventTo}) SELECT {$eventFrom} FROM load_numbers n CROSS JOIN load_templates t JOIN shipment_events x ON x.id IN (t.first_event, t.last_event) ORDER BY {$id}, x.id");
        $insert("INSERT INTO shipment_pieces ({$pieceTo}) SELECT {$pieceFrom} FROM load_numbers n CROSS JOIN load_templates t JOIN shipment_pieces x ON x.shipment_id = t.id ORDER BY {$id}, x.piece_no");
    });
    printf("%s shipments, %d s\n", number_format(min($round + 500, $rounds + 499) * $templates), microtime(true) - $began);
}

DB::statement('ANALYZE TABLE shipments, shipment_events, shipment_pieces');
