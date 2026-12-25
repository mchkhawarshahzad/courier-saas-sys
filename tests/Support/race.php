<?php

/*
 * One worker of ConcurrencyTest. Prints "ok" or "refused".
 * Usage: php tests/Support/race.php {scenario} {tenant id} {worker} {start time}
 */

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Branches\BranchManager;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Hub\Manifests;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\StaffManager;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Shipments\TrackingNumbers;
use App\Modules\Website\DomainManager;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Ramsey\Uuid\Uuid;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')) {
    exit('Only for tests.');
}

[, $scenario, $tenantId, $worker, $start] = $argv;
$tenant = Tenant::query()->findOrFail($tenantId);
$context = $app->make(TenantContext::class);

$action = match ($scenario) {
    'invite' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);
        $owner = User::query()->firstOrFail();
        $role = Role::query()->where('key', 'cashier')->value('ulid');

        return fn () => $app->make(StaffManager::class)->invite($owner, ['name' => "W{$worker}", 'email' => "w{$worker}@race.example"], [$role]);
    },
    'renew' => function () use ($app, $context, $tenant) {
        $context->enterPlatform();
        $subscription = Subscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $seen = $subscription->current_period_end->toIso8601String();

        return fn () => $app->make(SubscriptionManager::class)->renew($subscription, $seen, 'BT-1');
    },
    'book' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);
        $input = json_decode((string) getenv('RACE_INPUT'), true);

        return fn () => $app->make(ShipmentBooker::class)->book($input, User::query()->firstOrFail(), 'panel', Uuid::uuid5(Uuid::NAMESPACE_URL, getenv('RACE_SAME') ? 'same' : "w{$worker}")->toString());
    },
    'branch' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);

        return fn () => $app->make(BranchManager::class)->create(User::query()->firstOrFail(), ['code' => "W{$worker}", 'name' => "W{$worker}", 'type' => 'branch', 'line1' => '1 Road', 'city' => 'Lahore', 'country' => 'PK', 'parent_id' => null], []);
    },
    'merchant' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);

        return fn () => $app->make(MerchantManager::class)->create(User::query()->firstOrFail(), ['business_name' => "Shop {$worker}", 'contact_name' => 'A', 'phone' => '+92 300 1112223', 'line1' => '1 Road', 'city' => 'Lahore', 'country' => 'PK', 'billing_type' => 'cash']);
    },
    'rider' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);
        $branch = Branch::query()->firstOrFail();

        return fn () => $app->make(RiderManager::class)->create(User::query()->firstOrFail(), ['name' => "R{$worker}", 'email' => "r{$worker}@race.example", 'phone' => '1'], ['branch' => $branch->ulid], ['deliveries']);
    },
    // Every worker sends the same parcel out with another rider.
    'assign' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);
        $rider = Rider::query()->with('user')->orderBy('id')->skip((int) $worker)->firstOrFail();
        $shipment = Shipment::query()->firstOrFail();

        return fn () => $app->make(Dispatcher::class)->assign(User::query()->firstOrFail(), $rider, today()->toDateString(), [$shipment->ulid]);
    },
    // The same van is scanned in at several gates.
    'arrive' => function () use ($app, $context, $tenant) {
        $context->enter($tenant);
        $manifest = Manifest::query()->firstOrFail();
        $code = ShipmentPiece::query()->value('barcode');

        return fn () => $app->make(Manifests::class)->receive(User::query()->firstOrFail(), $manifest, $code, []);
    },
    'domain' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);

        return fn () => $app->make(DomainManager::class)->claim("d{$worker}.race.example");
    },
    'status' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);
        $shipment = Shipment::query()->firstOrFail();

        return fn () => $app->make(StatusMachine::class)->move($shipment, 'cancelled', User::query()->firstOrFail(), ['operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "s{$worker}")->toString(), 'expected' => 'booked', 'remarks' => 'Race']);
    },
    // 25,000 numbers each, in uneven blocks as bookings and imports take them.
    'numbers' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);

        return function () use ($app, $worker) {
            $out = fopen(getenv('RACE_DIR')."/{$worker}", 'w');

            for ($left = 25000, $i = 0; $left > 0; $left -= $size, $i++) {
                $size = min($left, [1, 1, 1, 7, 90][$i % 5]);
                $first = $app->make(TrackingNumbers::class)->reserve('tracking', $size);
                fwrite($out, implode("\n", range($first, $first + $size - 1))."\n");
            }
        };
    },
};
$run = $action();
usleep((int) max(0, ((float) $start - microtime(true)) * 1_000_000));

try {
    $run();
    echo 'ok';
} catch (DomainRuleViolation) {
    echo 'refused';
}
