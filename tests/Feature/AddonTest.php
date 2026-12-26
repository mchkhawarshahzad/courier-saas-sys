<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\Exceptions\LimitReached;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\CreditUse;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\TenantAddon;
use App\Modules\Billing\Models\UsageRecord;
use App\Modules\Billing\ShipmentCredits;
use App\Modules\Billing\TenantAddons;
use App\Modules\Billing\UsageMeter;
use App\Modules\Branches\Models\Branch;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Operations;
use Tests\TestCase;

class AddonTest extends TestCase
{
    use Operations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 10:00:00');
        $this->platformReady();
        $this->context()->enterPlatform();
    }

    /** What a test reads between two requests, it reads as the platform. */
    protected function call_(string $method, string $url, array $data = [])
    {
        try {
            return parent::call_($method, $url, $data);
        } finally {
            $this->context()->enterPlatform();
        }
    }

    /** @param  array<string, string>  $prices */
    private function addon(array $data, array $prices = ['monthly' => '10']): Addon
    {
        $addon = Addon::create(['name' => 'Extra', 'kind' => 'feature', 'is_public' => true, 'is_active' => true, ...$data]);

        foreach ($prices as $type => $amount) {
            $addon->prices()->create(['currency' => 'USD', 'price_type' => $type, 'amount' => $amount]);
        }

        return $addon;
    }

    private function buy(Tenant $tenant, Addon $addon, string $type = 'monthly', int $quantity = 1): ?PlatformInvoice
    {
        $this->signIn($tenant, $this->owner($tenant));
        $this->call_('post', $this->url($tenant, "/app/subscription/add-ons/{$addon->ulid}"), ['price_type' => $type, 'quantity' => $quantity])->assertSessionMissing('error')->assertSessionHasNoErrors();

        return $this->last($tenant);
    }

    private function last(Tenant $tenant): ?PlatformInvoice
    {
        return PlatformInvoice::query()->with('lines')->where('tenant_id', $tenant->id)->latest('id')->first();
    }

    private function pay(?PlatformInvoice $invoice): void
    {
        $this->context()->runAsPlatform(fn () => app(CompanyBilling::class)->record($invoice, 'bank', "T-{$invoice->number}"));
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        $this->artisan('billing:run')->assertSuccessful();
        $this->artisan('subscriptions:advance')->assertSuccessful();
        $this->context()->enterPlatform();
    }

    private function limit(Tenant $tenant, string $feature): ?int
    {
        return $this->in($tenant, fn () => app(Entitlements::class)->value($tenant, $feature));
    }

    /** A plan with room for so many shipments in a month. */
    private function shipper(int $limit): array
    {
        $this->plan('Starter')->features()->where('feature_key', 'monthly_shipments')->update(['value' => $limit]);
        $tenant = $this->tenant('alpha', 'Starter');
        $this->pay($this->last($tenant));
        $this->rates($tenant);

        return [$tenant, $this->branch($tenant, 'LHE')];
    }

    private function assertStopped(Tenant $tenant, Branch $branch): void
    {
        try {
            $this->book($tenant, $branch);
            $this->fail('A shipment was booked beyond the limit.');
        } catch (LimitReached) {
            $this->assertTrue(true);
        }
    }

    public function test_an_add_on_raises_a_limit_once_paid_renews_and_ends_when_it_is_stopped(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->pay($this->last($tenant));
        $addon = $this->addon(['name' => 'Five more people', 'feature_key' => 'staff_users', 'feature_value' => 5], ['monthly' => '10', 'annual' => '100']);
        $invoice = $this->buy($tenant, $addon, 'monthly', 2);
        $this->assertSame(['20.0000', 10], [$invoice->total, $this->limit($tenant, 'staff_users')]);
        $this->pay($invoice);
        $this->assertSame(20, $this->limit($tenant, 'staff_users'));

        $this->at('2026-06-25 10:00:00');
        $this->assertSame(['49.0000', '20.0000'], $this->last($tenant)->lines->pluck('net')->all());
        $this->pay($this->last($tenant));
        $held = TenantAddon::query()->firstOrFail();
        $this->assertSame('2026-08-01', $held->period_end->toDateString());

        $this->call_('put', $this->url($tenant, "/app/subscription/add-ons/{$held->ulid}/renewal"), ['on' => 0])->assertSessionMissing('error');
        $this->at('2026-07-25 10:00:00');
        $this->assertSame(['49.0000'], $this->last($tenant)->lines->pluck('net')->all());
        $this->at('2026-08-01 11:00:00');
        $this->assertSame([10, 'ended'], [$this->limit($tenant, 'staff_users'), $held->refresh()->status]);
    }

    public function test_an_unpaid_renewal_of_an_add_on_ends_it(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->pay($this->last($tenant));
        $this->pay($this->buy($tenant, $this->addon(['feature_key' => 'staff_users', 'feature_value' => 5])));
        $this->at('2026-06-25 10:00:00');
        $this->at('2026-07-20 10:00:00');
        $this->assertSame('ended', TenantAddon::query()->value('status'));
    }

    public function test_a_plan_contains_add_ons_and_a_free_one_ends_on_its_day(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $people = $this->addon(['feature_key' => 'staff_users', 'feature_value' => 5]);
        $branches = $this->addon(['name' => 'Branch', 'feature_key' => 'branches', 'feature_value' => 1]);
        $before = $this->limit($tenant, 'branches');
        DB::table('plan_addons')->insert(['plan_id' => $this->plan('Starter')->id, 'addon_id' => $people->id, 'quantity' => 3]);
        $this->assertSame(25, $this->limit($tenant, 'staff_users'));

        $this->signInAdmin($this->admin());
        $this->call_('post', $this->adminUrl("/companies/{$tenant->ulid}/add-ons/give"), ['addon' => $branches->ulid, 'quantity' => 2, 'until' => '2026-06-10', 'reason' => 'Sorry for the outage'])->assertSessionHas('status');
        $this->assertSame($before + 2, $this->limit($tenant, 'branches'));
        $this->at('2026-06-12 10:00:00');
        $this->assertSame($before, $this->limit($tenant, 'branches'));
        $this->assertSame(1, PlatformInvoice::query()->count());
    }

    public function test_a_feature_that_the_plan_lacks_can_be_bought_and_works(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $flag = collect(FeatureCatalogue::all())->filter(fn ($f, $k) => ($f['type'] ?? null) === 'switch' && $this->limit($tenant, $k) === 0)->keys()->first();
        $this->assertNotNull($flag);
        $this->pay($this->buy($tenant, $this->addon(['feature_key' => $flag, 'feature_value' => 1], ['one_time' => '99']), 'one_time'));
        $this->assertGreaterThan(0, $this->limit($tenant, $flag));
        $this->at('2027-06-01 10:00:00');
        $this->assertSame('active', TenantAddon::query()->value('status'));
    }

    public function test_shipments_use_the_plan_then_credits_then_pay_per_use(): void
    {
        [$tenant, $branch] = $this->shipper(1);
        $this->book($tenant, $branch);
        $this->assertStopped($tenant, $branch);

        $pack = $this->addon(['name' => 'Two shipments', 'kind' => 'credits', 'credits' => 2, 'validity_days' => 90], ['one_time' => '5']);
        $this->pay($this->buy($tenant, $pack, 'one_time'));
        $credits = app(ShipmentCredits::class);
        $this->assertSame(2, $credits->balance($tenant));
        $first = $this->book($tenant, $branch);
        $this->assertSame(1, $credits->balance($tenant));
        $this->assertSame($first->id, CreditUse::query()->latest('id')->value('shipment_id'));

        $this->buy($tenant, $this->addon(['name' => 'Beyond', 'kind' => 'metered', 'feature_key' => 'monthly_shipments', 'monthly_cap' => 2], ['usage' => '0.25']), 'usage');
        $this->book($tenant, $branch);
        $this->assertSame([0, 0], [$credits->balance($tenant), UsageRecord::query()->count()]);
        $this->book($tenant, $branch);
        $this->book($tenant, $branch);
        $this->assertStopped($tenant, $branch); // the cap
        $this->assertSame([5, 2], [$this->in($tenant, fn () => Shipment::query()->count()), UsageRecord::query()->count()]);

        // The month is closed once, on one invoice.
        $this->at('2026-07-01 10:00:00');
        $this->at('2026-07-01 11:00:00');
        $usage = PlatformInvoice::query()->with('lines')->where('kind', 'usage')->get();
        $this->assertCount(1, $usage);
        $this->assertSame([2, '0.5000'], [$usage[0]->lines[0]->quantity, $usage[0]->net]);
    }

    public function test_use_beyond_the_plan_stops_while_an_invoice_is_overdue(): void
    {
        [$tenant, $branch] = $this->shipper(1);
        $this->buy($tenant, $this->addon(['kind' => 'metered', 'feature_key' => 'monthly_shipments'], ['usage' => '0.25']), 'usage');
        $this->book($tenant, $branch);
        $this->book($tenant, $branch);
        PlatformInvoice::query()->update(['status' => 'open', 'due_at' => now()->subDay()]);
        $this->assertStopped($tenant, $branch);
    }

    public function test_credits_expire_oldest_first(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $credits = app(ShipmentCredits::class);
        $this->context()->runAsPlatform(function () use ($credits, $tenant) {
            $credits->grant($tenant, 10, null, note: 'Welcome');
            $credits->grant($tenant, 5, now()->addDays(3), note: 'Soon over');
            $credits->take($tenant, 2, 'Mistake');
        });
        $this->assertSame(13, $credits->balance($tenant));
        $this->at('2026-06-10 10:00:00');
        $this->assertSame(10, $credits->balance($tenant));
        $this->assertSame(10, (int) CreditUse::query()->latest('id')->value('balance_after'));
        $this->expectException(DomainRuleViolation::class);
        $this->context()->runAsPlatform(fn () => $credits->take($tenant, 11, 'Too many'));
    }

    public function test_a_carrier_on_sale_needs_its_add_on(): void
    {
        [$we, $other] = [$this->tenant('alpha', 'Business'), $this->tenant('beta', 'Business')];
        $this->assertTrue(TenantAddons::carrierOpen($we, 'dhl'));
        $dhl = $this->addon(['name' => 'DHL', 'kind' => 'carrier', 'carrier' => 'dhl'], ['monthly' => '30', 'usage' => '0.10']);
        $this->assertFalse(TenantAddons::carrierOpen($we, 'dhl'));
        $this->pay($this->last($we));
        $this->pay($this->buy($we, $dhl));
        $this->assertTrue(TenantAddons::carrierOpen($we, 'dhl'));
        $this->assertFalse(TenantAddons::carrierOpen($other, 'dhl'));

        // A second one is refused: one is enough.
        $this->call_('post', $this->url($we, "/app/subscription/add-ons/{$dhl->ulid}"), ['price_type' => 'monthly', 'quantity' => 1]);
        $this->assertSame(1, TenantAddon::query()->where('tenant_id', $we->id)->count());
        $this->signIn($other, $this->owner($other));
        $this->call_('post', $this->url($other, '/app/carriers'), ['carrier' => 'dhl', 'name' => 'Ours'])->assertRedirect();
        $this->assertSame(0, DB::table('carrier_accounts')->where('tenant_id', $other->id)->count());
    }

    public function test_api_requests_beyond_the_plan_are_counted_per_day(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->pay($this->last($tenant));
        $this->buy($tenant, $this->addon(['kind' => 'metered', 'feature_key' => 'api_requests'], ['usage' => '0.001']), 'usage');
        $use = fn () => app(UsageMeter::class)->beyond($tenant, 'api_requests', ['day:2026-06-01'], '2026-06', 'No more');
        $this->context()->runAsPlatform(function () use ($use) {
            $use();
            $use();
            $use();
        });
        $this->assertSame([1, 3], [UsageRecord::query()->count(), (int) UsageRecord::query()->sum('quantity')]);
        $this->assertSame('0.0030', Money::of('0.001', 'USD')->times(3)->amount());
    }

    public function test_one_company_never_reaches_the_add_ons_or_invoices_of_another(): void
    {
        [$a, $b] = [$this->tenant('alpha', 'Starter'), $this->tenant('beta', 'Starter')];
        $this->pay($this->last($b));
        $this->pay($this->buy($b, $this->addon(['feature_key' => 'staff_users', 'feature_value' => 5])));
        $held = TenantAddon::query()->firstOrFail();
        $this->signIn($a, $this->owner($a));
        $this->call_('put', $this->url($a, "/app/subscription/add-ons/{$held->ulid}/renewal"), ['on' => 0])->assertNotFound();

        foreach (['', '/pdf'] as $path) {
            $this->call_('get', $this->url($a, "/app/subscription/invoices/{$this->last($b)->ulid}{$path}"))->assertNotFound();
        }

        $this->call_('post', $this->url($a, "/app/subscription/invoices/{$this->last($b)->ulid}/pay"))->assertNotFound();
        $this->call_('get', $this->url($a, '/app/subscription/invoices'))->assertOk()->assertDontSee($this->last($b)->number);
        $this->assertTrue($held->refresh()->auto_renew);
    }
}
