<?php

namespace Database\Seeders;

use App\Core\Money\Money;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Discounts;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\PlatformCost;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\ProviderCosts;
use App\Modules\Billing\Refunds;
use App\Modules\Billing\ShipmentCredits;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Billing\TenantAddons;
use App\Modules\Identity\Models\User;
use App\Modules\Operations\RouteTimes;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\PlatformSupport;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The commercial side of the demo: what the platform sells, what companies paid, and what it costs. */
class DemoBilling
{
    private int $transfers = 0;

    public function __construct(private readonly CompanyBilling $billing, private readonly Invoicing $invoicing, private readonly PlatformSettings $settings, private readonly TenantContext $context) {}

    public function offer(): void
    {
        $this->settings->update([
            'seller_name' => 'Swiftroute Systems Ltd', 'seller_address' => "Unit 4, Wharf House\n12 Quay Street\nBristol BS1 4XY", 'seller_tax_number' => 'GB 000 0000 00',
            'bank_details' => "Example Bank\nIBAN GB00 EXMP 0000 0000 0000 00\nBIC EXMPGB00", 'tax_rates' => [['country' => 'GB', 'name' => 'VAT', 'rate' => '20'], ['country' => 'PL', 'name' => 'VAT', 'rate' => '23']],
        ]);
        $addons = [
            ['name' => 'Ten more staff accounts', 'kind' => 'feature', 'feature_key' => 'staff_users', 'feature_value' => 10, 'prices' => [['USD', 'monthly', '15'], ['USD', 'annual', '150']]],
            ['name' => 'Extra branch', 'kind' => 'feature', 'feature_key' => 'branches', 'feature_value' => 1, 'prices' => [['USD', 'monthly', '9'], ['USD', 'annual', '90']]],
            ['name' => '1,000 shipments', 'kind' => 'credits', 'credits' => 1000, 'validity_days' => 365, 'description' => 'Used when the shipments of your plan are gone.', 'prices' => [['USD', 'one_time', '35'], ['EUR', 'one_time', '33']]],
            ['name' => 'Shipments beyond the plan', 'kind' => 'metered', 'feature_key' => 'monthly_shipments', 'monthly_cap' => 5000, 'description' => 'Go on booking in a busy month. You pay for what you use.', 'prices' => [['USD', 'usage', '0.05']]],
            ['name' => 'DHL Express connection', 'kind' => 'carrier', 'carrier' => 'dhl', 'prices' => [['USD', 'monthly', '29'], ['USD', 'usage', '0.05']], 'costs' => [['Integration maintenance', 'month', '4']]],
            ['name' => 'Priority support', 'kind' => 'service', 'description' => 'An answer within two working hours.', 'prices' => [['USD', 'monthly', '79']], 'costs' => [['Helpline Partners', 'month', '45']]],
            ['name' => 'Training day', 'kind' => 'service', 'description' => 'Six hours online for your whole team.', 'prices' => [['USD', 'one_time', '290']], 'costs' => [['Freelance trainer', 'sale', '180']]],
        ];

        foreach ($addons as $i => $data) {
            $addon = Addon::create([...collect($data)->except(['prices', 'costs'])->all(), 'is_active' => true, 'is_public' => true, 'sort_order' => $i]);

            foreach ($data['prices'] as [$currency, $type, $amount]) {
                $addon->prices()->create(['currency' => $currency, 'price_type' => $type, 'amount' => $amount]);
            }

            foreach ($data['costs'] ?? [] as [$provider, $basis, $amount]) {
                $addon->costs()->create(['provider' => $provider, 'basis' => $basis, 'amount' => $amount, 'currency' => 'USD', 'effective_from' => '2020-01-01']);
            }
        }

        Coupon::create(['name' => 'Welcome offer', 'code' => 'WELCOME20', 'percent' => '20', 'invoices' => 3, 'scope' => 'plans', 'new_only' => true, 'max_companies' => 50, 'is_active' => true]);
    }

    /** Each period is invoiced a week ahead and paid just before it begins, up to today. */
    public function pay(SubscriptionManager $manager, Tenant $tenant, Carbon $real, bool $stopAtGrace): void
    {
        $periods = 0;
        // Plans without a trial begin with an invoice.
        $this->settle($tenant, PlatformInvoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->first());

        while (($s = Subscription::query()->with('plan')->where('tenant_id', $tenant->id)->firstOrFail())->current_period_end->lessThan($real)) {
            $end = $s->current_period_end->copy();
            Carbon::setTestNow($end->copy()->subDays(7));
            $invoice = $this->billing->due($tenant);

            if ($stopAtGrace && ++$periods > 1 && $s->billing_interval->advance($end)->greaterThan($real)) {
                Carbon::setTestNow($real);
                $manager->advance($s, $real);

                return;
            }

            Carbon::setTestNow($end->copy()->subHours(3));
            $this->settle($tenant, $invoice);
        }
    }

    /** What makes some of the companies different from each other. */
    public function finish(Carbon $real, PlatformAdmin $admin): void
    {
        $company = fn (string $slug) => Tenant::query()->where('slug', $slug)->firstOrFail();
        $addon = fn (string $name) => Addon::query()->where('name', $name)->firstOrFail();
        $at = fn (int $days, int $hour = 11) => Carbon::setTestNow($real->copy()->subDays($days)->setTime($hour, 10));
        $buy = function (Tenant $tenant, Addon $what, string $type, int $quantity = 1, bool $paid = true): void {
            $held = $this->billing->buy($tenant, $what, $type === 'usage' ? null : $type, $quantity);
            $invoice = PlatformInvoice::query()->where('tenant_id', $tenant->id)->where('kind', 'order')->latest('id')->first();

            if ($paid && $held->status === 'pending') {
                $this->settle($tenant, $invoice);
            }
        };

        $karakoram = $company('karakoram');
        $delta = $company('delta-parcel');
        BillingProfile::of($karakoram->id)->fill(['name' => 'Karakoram Express (Pvt) Ltd', 'address' => "14 Station Road\nLahore", 'tax_number' => 'NTN 0000000-0', 'email' => 'accounts@karakoram.example'])->save();

        $at(40);
        $buy($karakoram, $addon('Training day'), 'one_time');
        $at(24);
        $buy($karakoram, $addon('Priority support'), 'monthly');
        $at(20);
        $buy($delta, $addon('1,000 shipments'), 'one_time', 2);
        $buy($delta, $addon('Ten more staff accounts'), 'monthly');
        $at(16);
        $buy($company('baltica'), $addon('DHL Express connection'), 'monthly');
        $buy($company('baltica'), $addon('Shipments beyond the plan'), 'usage');
        $at(12);
        app(TenantAddons::class)->give($company('marisol'), $addon('Extra branch'), 2, null, 'Agreed in the contract', $admin->name);
        app(ShipmentCredits::class)->grant($company('savanna-swift'), 200, now()->addDays(60), note: 'For the outage in the first week');
        $this->invoicing->credit($company('baltica'), Money::of('20', 'USD'), 'Thank you for the referral');
        app(Discounts::class)->add($company('tanjung'), 'WELCOME20', $admin->name, 'USD');

        $training = PlatformInvoice::query()->with(['lines', 'payments'])->where('tenant_id', $karakoram->id)->whereHas('lines', fn ($q) => $q->where('addon_id', $addon('Training day')->id))->firstOrFail();
        app(Refunds::class)->make($training->payments[0], [$training->lines[0]->id => '50'], 'The training ended an hour early', (string) Str::uuid(), 'OUT-0001');

        $at(2);
        $buy($karakoram, $addon('Extra branch'), 'annual', 1, paid: false);
        $this->billing->change($company('delta-parcel'), Plan::query()->where('name', 'Professional')->firstOrFail(), BillingInterval::Monthly, Money::of('149', 'USD'));

        foreach (range(0, 2) as $back) {
            foreach ([['hosting', 'Servers and storage', 'Example Cloud', '185'], ['messages', 'Sending email', 'Example Mail', '25']] as [$category, $what, $to, $amount]) {
                $day = $real->copy()->startOfMonth()->subMonths($back);
                PlatformCost::create(['kind' => 'typed', 'category' => $category, 'description' => $what, 'provider' => $to, 'amount' => $amount, 'currency' => 'USD', 'quantity' => 1, 'incurred_on' => $day->toDateString(), 'recorded_by' => $admin->name]);
            }
        }

        Carbon::setTestNow($real);

        foreach ([2, 1, 0] as $back) {
            app(ProviderCosts::class)->month($real->copy()->startOfMonth()->subMonths($back));
        }

        $this->tickets($company, $admin, $at);
        Carbon::setTestNow($real);
        Artisan::call('usage:record', ['--days' => 80]);
        Artisan::call('billing:run');
        $this->health($real);
        $this->context->enterPlatform();
    }

    /** @param  \Closure(string): Tenant  $company */
    private function tickets(\Closure $company, PlatformAdmin $admin, \Closure $at): void
    {
        $support = app(PlatformSupport::class);
        $ask = function (string $slug, int $days, string $subject, string $topic, string $priority, string $body) use ($company, $support, $at) {
            $at($days, 9);
            $tenant = $company($slug);

            return $this->context->run($tenant, fn () => $support->ask($tenant, User::query()->where('email', 'like', '%@'.$slug.'.example')->orderBy('id')->firstOrFail(), ['subject' => $subject, 'topic' => $topic, 'priority' => $priority, 'body' => $body, 'operation_id' => (string) Str::uuid()], null));
        };
        $answer = fn ($ticket, string $body, string $then) => $support->answer($ticket->load(['tenant', 'user']), $admin, $body, $then, (string) Str::uuid(), null);

        $first = $ask('karakoram', 9, 'Labels are cut off at the bottom', 'problem', 'high', 'Since we changed the printer, the last line of each label is missing.');
        $at(9, 10);
        $answer($first, 'Please choose the 4 × 6 inch label under Settings, Shipments. Your printer uses that paper.', 'solved');
        $second = $ask('delta-parcel', 3, 'What do we pay if we change the plan now?', 'billing', 'normal', 'Our period ends in two weeks. Do we lose what we paid?');
        $at(3, 12);
        $answer($second, 'No. What is left of your period is taken off the price. You see the exact amount before you confirm.', 'waiting');
        $ask('savanna-swift', 1, 'Can riders see their route on a map?', 'how', 'normal', 'We would like to plan the stops for them.');
    }

    /** What the page System shows after some days of work. */
    private function health(Carbon $now): void
    {
        foreach ([['tenant.shipments.index', 420, 95, [180, 170, 40, 20, 10]], ['tenant.dashboard', 260, 120, [20, 110, 90, 30, 10]], ['tenant.tracking', 1900, 34, [1700, 160, 30, 10]], ['tenant.reports.show', 35, 640, [0, 2, 5, 9, 12, 6, 1]]] as [$route, $requests, $average, $spread]) {
            DB::table('route_hours')->insert(['route' => $route, 'hour' => $now->copy()->subHours(2)->startOfHour(), 'requests' => $requests, 'failures' => 0, 'total_ms' => $requests * $average, 'worst_ms' => 0,
                ...array_combine(array_map(fn ($l) => "under_{$l}", RouteTimes::LIMITS), array_pad($spread, 7, 0))]);
        }

        $issue = ['first_at' => $now->copy()->subDays(4), 'last_at' => $now->copy()->subHours(3), 'told_at' => $now->copy()->subDays(4)];
        DB::table('system_issues')->insert([
            ['fingerprint' => sha1('demo-1'), 'kind' => 'error', 'title' => 'ConnectionException: cURL error n: Connection timed out', 'place' => 'app/Modules/Shops/ShopOrders.php:88', 'details' => 'In background', 'times' => 6, 'worst_ms' => null, ...$issue],
            ['fingerprint' => sha1('demo-2'), 'kind' => 'query', 'title' => 'select count(*) from `shipments` where `tenant_id` = ? and `receiver_city` like ?', 'place' => 'GET tenant.shipments.index', 'details' => '', 'times' => 14, 'worst_ms' => 870, ...$issue],
        ]);
    }

    private function settle(Tenant $tenant, ?PlatformInvoice $invoice): void
    {
        if ($invoice?->isOpen()) {
            $this->billing->record($invoice, 'bank', sprintf('BT-%s-%03d', strtoupper(substr($tenant->slug, 0, 3)), ++$this->transfers));
        }
    }
}
