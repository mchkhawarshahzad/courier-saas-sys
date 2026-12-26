<?php

namespace Tests\Feature;

use App\Core\Money\Money;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Earnings;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\PlatformCost;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Refunds;
use App\Modules\Platform\Models\PlatformTicket;
use App\Modules\Platform\Notifications\PlatformTicketNotice;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Operations;
use Tests\TestCase;

class PlatformMoneyTest extends TestCase
{
    use Operations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-10 10:00:00');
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

    private function last(Tenant $tenant): PlatformInvoice
    {
        return PlatformInvoice::query()->with(['lines', 'payments'])->where('tenant_id', $tenant->id)->latest('id')->firstOrFail();
    }

    private function pay(Tenant $tenant, string $method = 'bank'): PlatformInvoice
    {
        $this->context()->runAsPlatform(fn () => app(CompanyBilling::class)->record($this->last($tenant), $method, 'T-'.Str::random(6)));

        return $this->last($tenant);
    }

    private function june(): Earnings
    {
        return new Earnings('USD', now()->startOfMonth(), now()->endOfMonth());
    }

    public function test_revenue_costs_and_profit_add_up(): void
    {
        $a = $this->tenant('alpha', 'Starter');
        $b = $this->tenant('beta', 'Business');
        $first = $this->pay($a);
        $this->pay($b);
        $addon = Addon::create(['name' => 'Text messages', 'kind' => 'service', 'is_public' => true, 'is_active' => true]);
        $addon->prices()->create(['currency' => 'USD', 'price_type' => 'one_time', 'amount' => '100']);
        $addon->costs()->create(['provider' => 'Telco', 'basis' => 'sale', 'amount' => '60', 'currency' => 'USD', 'effective_from' => '2026-01-01']);
        $this->signInAdmin($this->admin());
        $this->call_('post', $this->adminUrl("/companies/{$a->ulid}/add-ons/sell"), ['addon' => $addon->ulid, 'price_type' => 'one_time', 'quantity' => 1])->assertSessionHas('status');
        $this->pay($a);
        $this->artisan('billing:costs')->assertSuccessful();
        $this->artisan('billing:costs')->assertSuccessful();
        $this->call_('post', $this->adminUrl('/money/costs'), ['category' => 'hosting', 'description' => 'Servers', 'amount' => '40', 'currency' => 'USD', 'incurred_on' => '2026-06-02'])->assertSessionHas('status');

        $e = $this->june();
        $this->assertSame(['548.0000', '548.0000', '100.0000', '448.0000'], [$e->cash()['net']->amount(), $e->revenue()->amount(), $e->cost()->amount(), $e->profit()->amount()]);
        $this->assertSame(['448.0000', '100.0000'], [$e->byIncome()['recurring']->amount(), $e->byIncome()['one_time']->amount()]);
        $this->assertSame([$b->id => '399.0000', $a->id => '149.0000'], array_map(fn (Money $m) => $m->amount(), $e->byTenant()));
        $this->assertSame(40.0, Earnings::margin($e->byAddon()[$addon->id], $e->costsByAddon()[$addon->id]));

        // A refund, credit given away and a reversed cost change the result by exactly their amount.
        $this->context()->runAsPlatform(fn () => app(Refunds::class)->make($first->payments[0], [$first->lines[0]->id => '9'], 'Kindness', (string) Str::uuid()));
        $this->call_('post', $this->adminUrl("/companies/{$b->ulid}/credit"), ['direction' => 'add', 'amount' => '5', 'currency' => 'USD', 'reason' => 'Outage'])->assertSessionHas('status');
        $cost = PlatformCost::query()->where('kind', 'typed')->firstOrFail();
        $reverse = fn () => $this->call_('post', $this->adminUrl("/money/costs/{$cost->ulid}/reverse"));
        $reverse();
        $reverse();
        $e = $this->june();
        $this->assertSame(['539.0000', '539.0000', '60.0000', '474.0000'], [$e->cash()['net']->amount(), $e->revenue()->amount(), $e->cost()->amount(), $e->profit()->amount()]);

        $this->call_('get', $this->adminUrl('/money'))->assertOk()->assertSee('Text messages')->assertSee('40%');
        $this->call_('get', $this->adminUrl('/money/costs'))->assertOk()->assertSee('Reversed');
    }

    public function test_money_paid_with_credit_is_not_received_twice(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->context()->runAsPlatform(fn () => app(Invoicing::class)->receive($this->last($tenant), 'bank', 'x', Money::of('98', 'USD'), 'x'));
        $this->context()->runAsPlatform(fn () => app(Invoicing::class)->issue($tenant, 'manual', 'USD', [['kind' => 'manual', 'description' => 'Training', 'quantity' => 1, 'amount' => Money::of('30', 'USD'), 'income' => 'one_time']], now()));
        $this->assertSame('paid', $this->last($tenant)->status);
        $e = $this->june();
        $this->assertSame(['98.0000', '79.0000'], [$e->cash()['net']->amount(), $e->revenue()->amount()]);
    }

    public function test_every_day_of_use_is_kept_once_and_shown(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->rates($tenant);
        $branch = $this->branch($tenant, 'LHE');
        $this->book($tenant, $branch);
        $this->book($tenant, $branch);
        $this->travel(1)->days();
        $this->artisan('usage:record')->assertSuccessful();
        $this->artisan('usage:record')->assertSuccessful();
        $rows = DB::table('tenant_usage_days')->where('tenant_id', $tenant->id)->get();
        $this->assertSame([1, 2, 1], [$rows->count(), (int) $rows[0]->shipments, (int) $rows[0]->branches]);
        $this->signInAdmin($this->admin());
        $this->call_('get', $this->adminUrl('/usage'))->assertOk()->assertSee($tenant->name);
    }

    public function test_a_company_asks_and_the_platform_answers(): void
    {
        Notification::fake();
        Storage::fake(config('filesystems.default'));
        [$a, $b] = [$this->tenant('alpha', 'Starter'), $this->tenant('beta', 'Starter')];
        $owner = $this->owner($a);
        $this->signIn($a, $owner);
        $ask = ['subject' => 'Labels are cut off', 'topic' => array_key_first(PlatformTicket::TOPICS), 'priority' => 'normal', 'body' => 'On our printer.', 'operation_id' => (string) Str::uuid()];
        $this->call_('post', $this->url($a, '/app/platform-support'), $ask + ['file' => UploadedFile::fake()->image('label.png')])->assertSessionHasNoErrors();
        $this->call_('post', $this->url($a, '/app/platform-support'), $ask);
        $this->context()->enterPlatform();
        $ticket = PlatformTicket::query()->with('messages')->sole();
        $this->assertCount(1, $ticket->messages);
        Notification::assertSentOnDemand(PlatformTicketNotice::class);

        $this->signInAdmin($this->admin());
        $answer = fn (string $body, string $then) => $this->call_('post', $this->adminUrl("/tickets/{$ticket->ulid}"), ['body' => $body, 'then' => $then, 'operation_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $answer('Their printer is old.', 'note');
        $answer('Choose the 4 by 6 paper size.', 'waiting');
        $this->call_('get', $this->adminUrl("/tickets/{$ticket->ulid}"))->assertOk()->assertSee('Their printer is old.');
        $this->call_('get', $this->adminUrl("/tickets/{$ticket->ulid}/files/{$ticket->messages[0]->ulid}"))->assertOk();
        Notification::assertSentTo($owner, PlatformTicketNotice::class);

        $this->signIn($a, $owner);
        $this->call_('get', $this->url($a, "/app/platform-support/{$ticket->ulid}"))->assertOk()->assertSee('4 by 6')->assertDontSee('Their printer is old.');
        $this->signIn($b, $this->owner($b));
        $this->call_('get', $this->url($b, "/app/platform-support/{$ticket->ulid}"))->assertNotFound();
        $this->call_('post', $this->url($b, "/app/platform-support/{$ticket->ulid}"), ['body' => 'Hi', 'operation_id' => (string) Str::uuid()])->assertNotFound();
        $this->call_('get', $this->url($b, "/app/platform-support/{$ticket->ulid}/files/{$ticket->messages[0]->ulid}"))->assertNotFound();
    }

    public function test_every_screen_of_the_money_side_opens_and_its_forms_save(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->pay($tenant);
        $this->signInAdmin($this->admin());
        $post = fn (string $m, string $path, array $data) => $this->call_($m, $this->adminUrl($path), $data)->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect();
        $see = fn (string $path) => $this->call_('get', $this->adminUrl($path))->assertOk();

        $post('put', '/settings/billing', ['seller_name' => 'Swiftroute Inc.', 'seller_address' => "1 Main Street\nTown", 'bank_details' => 'IBAN PK00', 'invoice_prefix' => 'SR-', 'invoice_days_before' => 5, 'payment_terms_days' => 10, 'card_retry_days' => '1, 4', 'taxes' => [['country' => 'PK', 'name' => 'GST', 'rate' => '16']]]);
        $see('/settings')->assertSee('Swiftroute Inc.')->assertSee('1, 4');

        foreach ([['kind' => 'feature', 'feature_key' => 'staff_users', 'feature_value' => 5], ['kind' => 'credits', 'credits' => 100, 'validity_days' => 30], ['kind' => 'carrier', 'carrier' => 'dhl'], ['kind' => 'metered', 'metered_key' => 'monthly_shipments', 'monthly_cap' => 500], ['kind' => 'service']] as $i => $data) {
            $post('post', '/addons', ['name' => "Add-on {$i}", 'is_active' => 1, 'is_public' => 1, 'sort_order' => 1, 'prices' => [['currency' => 'USD', 'price_type' => $data['kind'] === 'metered' ? 'usage' : 'one_time', 'amount' => '9.50'], ...($data['kind'] === 'metered' ? [] : [['currency' => 'PKR', 'price_type' => 'monthly', 'amount' => '2500']])], ...$data]);
        }

        $addon = Addon::query()->where('kind', 'feature')->firstOrFail();
        $post('post', "/addons/{$addon->ulid}/costs", ['provider' => 'Us', 'basis' => 'month', 'amount' => '1.25', 'currency' => 'USD', 'effective_from' => '2026-06-01']);
        $see('/addons')->assertSee('Add-on 4');
        $see('/addons/create');
        $see("/addons/{$addon->ulid}/edit")->assertSee('Us');

        $post('post', '/coupons', ['name' => 'Launch', 'code' => 'launch25', 'type' => 'percent', 'percent' => '25', 'invoices' => 3, 'scope' => 'chosen', 'addons' => [$addon->ulid], 'plans' => [$this->plan('Starter')->ulid], 'is_active' => 1]);
        $coupon = Coupon::query()->sole();
        $this->assertSame(2, $coupon->items()->count());
        $see('/coupons')->assertSee('LAUNCH25');
        $see('/coupons/create');
        $see("/coupons/{$coupon->ulid}/edit");
        $see('/plans/create')->assertSee('Add-ons in this plan');

        $company = "/companies/{$tenant->ulid}";
        $post('post', "{$company}/add-ons/sell", ['addon' => $addon->ulid, 'price_type' => 'one_time', 'quantity' => 2]);
        $post('post', "{$company}/add-ons/give", ['addon' => $addon->ulid, 'quantity' => 1, 'reason' => 'Pilot']);
        $post('post', "{$company}/shipment-credits", ['direction' => 'add', 'quantity' => 50, 'note' => 'Welcome']);
        $post('post', "{$company}/coupon", ['code' => 'LAUNCH25']);
        $post('post', "{$company}/invoices", ['description' => 'Training day', 'quantity' => 2, 'amount' => '150', 'currency' => 'USD', 'income' => 'one_time']);
        $see($company)->assertSee('Pilot')->assertSee('Launch')->assertSee('Waiting for payment');
        $invoice = $this->last($tenant);
        $this->assertSame(['SR-000003', '348.0000', '2026-06-20'], [$invoice->number, $invoice->total, $invoice->due_at->toDateString()]);
        $see('/invoices?status=open')->assertSee('SR-000003');
        $see("/invoices/{$invoice->ulid}")->assertSee('Training day')->assertSee('GST');
        $see("/invoices/{$invoice->ulid}/pdf")->assertHeader('Content-Type', 'application/pdf');
        $post('post', "/invoices/{$invoice->ulid}/payments", ['amount' => '348', 'method' => 'cash', 'reference' => 'R1', 'received_on' => '2026-06-10']);
        $post('post', "/invoices/{$invoice->ulid}/refunds", ['payment' => $this->last($tenant)->payments[0]->ulid, 'lines' => [$invoice->lines[0]->id => '34.80'], 'reason' => 'One hour less', 'operation_id' => (string) Str::uuid()]);
        $see("/invoices/{$invoice->ulid}")->assertSee('One hour less');
        $see('/money')->assertSee('Add-ons');
        $see('/tickets');

        $this->signIn($tenant, $this->owner($tenant));

        foreach (['', '/plans', '/plans/preview?plan='.$this->plan('Business')->ulid.'&interval=monthly', '/add-ons', '/invoices', "/invoices/{$invoice->ulid}", "/invoices/{$invoice->ulid}/pdf"] as $path) {
            $this->call_('get', $this->url($tenant, "/app/subscription{$path}"))->assertOk();
        }

        $this->call_('get', $this->url($tenant, '/app/platform-support'))->assertOk();
    }

    public function test_only_people_with_the_permission_see_and_change_the_subscription(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->signIn($tenant, $this->staff($tenant, 'cashier'));
        $this->call_('get', $this->url($tenant, '/app/subscription/invoices'))->assertForbidden();
        $this->call_('post', $this->url($tenant, '/app/subscription/plan'), ['plan' => $this->plan('Business')->ulid, 'interval' => 'monthly'])->assertForbidden();
        $this->call_('delete', $this->url($tenant, '/app/subscription/card'))->assertForbidden();
        $this->call_('get', $this->url($tenant, '/app/platform-support'))->assertForbidden();
    }
}
