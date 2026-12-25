<?php

/*
 * One worker of ConcurrencyTest. Prints "ok" or "refused".
 * Usage: php tests/Support/race.php {scenario} {tenant id} {worker} {start time}
 */

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\StaffManager;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;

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
};
$run = $action();
usleep((int) max(0, ((float) $start - microtime(true)) * 1_000_000));

try {
    $run();
    echo 'ok';
} catch (DomainRuleViolation) {
    echo 'refused';
}
