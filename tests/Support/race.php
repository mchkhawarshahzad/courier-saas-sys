<?php

/*
 * One worker of ConcurrencyTest. Prints "ok" or "refused".
 * Usage: php tests/Support/race.php {scenario} {tenant id} {worker} {start time}
 */

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Discounts;
use App\Modules\Billing\Invoicing as PlatformInvoicing;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\ShipmentCredits;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Branches\BranchManager;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Handovers;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Finance\BillingRun;
use App\Modules\Finance\CashDesk;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Payments;
use App\Modules\Finance\Payouts;
use App\Modules\Finance\Settlements;
use App\Modules\Hub\Manifests;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\StaffManager;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use App\Modules\Partners\PartnerStatements;
use App\Modules\RiderApp\ActionInbox;
use App\Modules\RiderApp\Models\RiderDevice;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Shipments\TrackingNumbers;
use App\Modules\Shops\Models\Integration;
use App\Modules\Shops\ShopOrders;
use App\Modules\Support\Claims;
use App\Modules\Support\Models\Claim;
use App\Modules\Website\DomainManager;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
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

        return fn () => $app->make(ShipmentBooker::class)->book($input, User::query()->firstOrFail(), 'panel', Uuid::uuid5(Uuid::NAMESPACE_URL, getenv('RACE_SAME') ? 'same' : getenv('RACE_TAG')."w{$worker}")->toString());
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

        return fn () => $app->make(Dispatcher::class)->assign(User::query()->firstOrFail(), $rider, now('Asia/Karachi')->toDateString(), [$shipment->ulid]);
    },
    // The same van is scanned in at several gates.
    'arrive' => function () use ($app, $context, $tenant) {
        $context->enter($tenant);
        $manifest = Manifest::query()->firstOrFail();
        $code = ShipmentPiece::query()->value('barcode');

        return fn () => $app->make(Manifests::class)->receive(User::query()->firstOrFail(), $manifest, $code, []);
    },
    // One money action, as several people press the button. RACE_SAME: one person, twice.
    'money' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);
        $actor = User::query()->orderBy('id')->firstOrFail();
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, getenv('RACE_SAME') ? 'same' : "w{$worker}")->toString();
        $merchant = Merchant::query()->first();
        $branch = Branch::query()->orderBy('id')->firstOrFail();

        return match (getenv('RACE_DO')) {
            'hand-in' => fn () => $app->make(CashDesk::class)->handOver($actor, Rider::query()->with('user')->firstOrFail(), $branch, 'PKR', null, $id),
            'count' => fn () => $app->make(CashDesk::class)->count($actor, CashTransfer::query()->firstOrFail(), CashTransfer::query()->value('amount')),
            'settle' => fn () => $app->make(Settlements::class)->prepare($actor, $merchant, 'PKR', ['collections' => CashCollection::query()->pluck('ulid')->all(), 'charges' => true], $id),
            'pay-out' => fn () => $app->make(Payouts::class)->settlementInCash($actor, $s = Settlement::query()->firstOrFail(), $s->money('net'), $branch, 'Nadia', $id),
            'invoice' => fn () => $app->make(Invoicing::class)->issue($merchant, 'PKR', $actor, ['operation_id' => $id]) ?? throw new DomainRuleViolation('Nothing left.'),
            'schedule' => fn () => $app->make(BillingRun::class)->run(),
            'payment' => fn () => $app->make(Payments::class)->record($actor, $merchant, Money::of('1000', 'PKR'), $branch, [], $id),
            'partner-prepare' => fn () => $app->make(PartnerStatements::class)->prepare($actor, Partner::query()->firstOrFail(), 'PKR', date('Y-m-d', time() + 86400), ['amount' => null, 'note' => null], $id),
            'hand-to-carrier' => fn () => $app->make(Handovers::class)->book($actor, Shipment::query()->firstOrFail(), CarrierAccount::query()->firstOrFail(), ['number' => "N{$worker}"]),
            'claim-pay' => fn () => $app->make(Claims::class)->pay(Claim::query()->firstOrFail(), $actor, null, null, null, $id),
            'partner-pay' => fn () => $app->make(PartnerStatements::class)->pay($actor, PartnerStatement::query()->firstOrFail(), $branch, null),
            'refund' => fn () => $app->make(Payouts::class)->refund($actor, $merchant, Money::of('1000', 'PKR'), $branch, null, $id),
        };
    },
    // Money and codes of the platform. Workers take turns through the companies in RACE_COMPANIES.
    'platform' => function () use ($app, $context, $tenant, $worker) {
        $context->enterPlatform();
        $invoice = PlatformInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $companies = json_decode((string) getenv('RACE_COMPANIES'), true) ?: [$tenant->id];
        $company = Tenant::query()->findOrFail($companies[$worker % count($companies)]);

        return match (getenv('RACE_DO')) {
            // The webhook and the return page bring the same payment.
            'report' => fn () => $app->make(PlatformInvoicing::class)->receive($invoice, 'card', 'stripe:pi_1', $invoice->due(), 'pi_1'),
            'record' => fn () => $app->make(CompanyBilling::class)->record($invoice, 'bank', "T-{$worker}"),
            'coupon' => fn () => $app->make(Discounts::class)->add($company, 'FEW', "W{$worker}", 'USD'),
            'take' => fn () => $app->make(ShipmentCredits::class)->take($tenant, 2, 'Race'),
        };
    },
    // The same batch of the rider app, several times at once.
    'phone' => function () use ($app, $context, $tenant, $worker) {
        $context->enter($tenant);
        $rider = Rider::query()->with('user')->firstOrFail();
        $device = RiderDevice::query()->create(['user_id' => $rider->user_id, 'installation' => Uuid::uuid4()->toString(), 'name' => "P{$worker}", 'platform' => 'android', 'app_version' => '1.0.0', 'token_hash' => hash('sha256', $worker)]);

        return function () use ($app, $rider, $device) {
            foreach ($app->make(ActionInbox::class)->receive($rider, $device, now(), false, json_decode((string) getenv('RACE_INPUT'), true)) as $result) {
                $result['status'] === 'done' || throw new DomainRuleViolation((string) $result['message']);
            }
        };
    },
    // The same request to the API, several times at once. The answers are left for the test to compare.
    'api' => function () use ($app, $worker) {
        $input = json_decode((string) getenv('RACE_INPUT'), true);
        $request = Request::create($input['url'], 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$input['token'], 'HTTP_IDEMPOTENCY_KEY' => $input['key'], 'CONTENT_TYPE' => 'application/json'], content: json_encode($input['body']));

        return function () use ($app, $request, $worker, $input) {
            $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
            file_put_contents("{$input['dir']}/{$worker}", $response->getStatusCode().' '.$response->getContent());
        };
    },
    // The same order of a shop, by webhook and by the regular round at the same moment.
    'shop' => function () use ($app, $context, $tenant) {
        $context->enter($tenant);
        $shop = Integration::query()->firstOrFail();
        $orders = $app->make(ShopOrders::class);

        return fn () => $orders->book($orders->take($shop, json_decode((string) getenv('RACE_INPUT'), true)))->state === 'booked' ?: throw new DomainRuleViolation('Not booked.');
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
