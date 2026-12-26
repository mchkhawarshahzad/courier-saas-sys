<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Discounts;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Refunds;
use App\Modules\Platform\TenantLifecycle;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformBillingTest extends TestCase
{
    use RefreshDatabase;

    private CompanyBilling $billing;

    private Invoicing $invoicing;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 10:00:00');
        $this->platformReady();
        $this->context()->enterPlatform();
        $this->billing = app(CompanyBilling::class);
        $this->invoicing = app(Invoicing::class);
    }

    private function sub(Tenant $tenant): Subscription
    {
        return Subscription::query()->with('plan')->where('tenant_id', $tenant->id)->firstOrFail();
    }

    private function last(Tenant $tenant): PlatformInvoice
    {
        return PlatformInvoice::query()->with('lines')->where('tenant_id', $tenant->id)->latest('id')->firstOrFail();
    }

    private function pay(PlatformInvoice $invoice, string $reference = 'T-1', ?string $amount = null): void
    {
        $this->billing->record($invoice, 'bank', $reference, $amount === null ? null : Money::of($amount, $invoice->currency));
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        $this->artisan('billing:run')->assertSuccessful();
        $this->artisan('subscriptions:advance')->assertSuccessful();
        $this->context()->enterPlatform();
    }

    private function paidUp(string $plan = 'Starter', string $slug = 'alpha'): Tenant
    {
        $tenant = $this->tenant($slug, $plan);
        $this->pay($this->last($tenant));

        return $tenant;
    }

    private function price(string $plan, BillingInterval $interval = BillingInterval::Monthly): Money
    {
        return $this->plan($plan)->priceFor('USD', $interval);
    }

    public function test_a_period_is_invoiced_once_before_it_starts_and_renewed_by_its_payment(): void
    {
        $tenant = $this->paidUp();
        $this->at('2026-06-23 10:00:00');
        $this->assertSame(1, PlatformInvoice::query()->count());

        $this->at('2026-06-24 10:00:00');
        $this->at('2026-06-24 11:00:00');
        $this->assertSame(2, PlatformInvoice::query()->count());
        $invoice = $this->last($tenant);
        $this->assertSame(['49.0000', 'INV-000002', '2026-07-01'], [$invoice->total, $invoice->number, $invoice->due_at->toDateString()]);

        // Before the payment nothing moves, and afterwards the periods join without a gap.
        $this->assertSame('2026-07-01', $this->sub($tenant)->current_period_end->toDateString());
        $this->pay($invoice);
        $this->assertSame(['2026-07-01', '2026-08-01'], [$this->sub($tenant)->current_period_start->toDateString(), $this->sub($tenant)->current_period_end->toDateString()]);
        $this->at('2026-07-02 10:00:00');
        $this->assertSame('active', $this->sub($tenant)->status->value);
        $this->assertSame(2, PlatformInvoice::query()->count());
    }

    public function test_one_run_invoices_every_company(): void
    {
        $companies = array_map(fn (string $slug) => $this->paidUp('Starter', $slug), ['alpha', 'beta', 'gamma']);
        $before = PlatformInvoice::query()->count();
        $this->at($this->sub($companies[0])->current_period_end->copy()->subDay()->toDateTimeString());
        $this->assertSame($before + 3, PlatformInvoice::query()->count());
    }

    public function test_the_same_payment_counts_once_and_too_much_becomes_credit(): void
    {
        $tenant = $this->paidUp();
        $this->at('2026-06-25 10:00:00');
        $invoice = $this->last($tenant);
        $pay = fn () => $this->invoicing->receive($invoice, 'stripe', 'stripe:pi_1', Money::of('60', 'USD'), 'pi_1');
        $this->assertSame($pay()->id, $pay()->id);
        $this->assertSame(1, PlatformPayment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame('11.0000', Invoicing::balance($tenant, 'USD')->amount());
        $this->assertSame('2026-08-01', $this->sub($tenant)->current_period_end->toDateString());

        // A second, different payment for a paid invoice is money of the company, not another month.
        $this->invoicing->receive($invoice, 'stripe', 'stripe:pi_2', Money::of('49', 'USD'), 'pi_2');
        $this->assertSame('60.0000', Invoicing::balance($tenant, 'USD')->amount());
        $this->assertSame('2026-08-01', $this->sub($tenant)->current_period_end->toDateString());

        // The credit pays the next invoice by itself.
        $this->at('2026-07-25 10:00:00');
        $this->assertSame('paid', $this->last($tenant)->status);
        $this->assertSame('11.0000', Invoicing::balance($tenant, 'USD')->amount());
        $this->assertSame('2026-09-01', $this->sub($tenant)->current_period_end->toDateString());
    }

    public function test_the_same_bank_reference_is_refused_for_the_same_invoice(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->pay($this->last($tenant), 'TRX 9', '20');
        $this->assertSame('29.0000', $this->last($tenant)->due()->amount());
        $this->expectException(DomainRuleViolation::class);
        $this->pay($this->last($tenant), 'trx 9', '20');
    }

    public function test_a_first_period_that_is_never_paid_ends_and_a_payment_opens_it_again(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $invoice = $this->last($tenant);
        $this->assertSame('2026-06-15', $invoice->due_at->toDateString());
        $this->at('2026-06-16 10:00:00');
        $this->assertSame('active', $this->sub($tenant)->status->value);
        $this->at('2026-06-23 10:00:00');
        $this->assertSame('expired', $this->sub($tenant)->status->value);

        Carbon::setTestNow('2026-06-28 10:00:00');
        $this->pay($invoice->refresh());
        $this->assertSame(['active', '2026-07-28'], [$this->sub($tenant)->status->value, $this->sub($tenant)->current_period_end->toDateString()]);
    }

    public function test_tax_follows_the_country_and_is_rounded_per_line(): void
    {
        app(PlatformSettings::class)->update(['tax_rates' => [['country' => 'PK', 'name' => 'GST', 'rate' => '17.5'], ['country' => 'AE', 'name' => 'VAT', 'rate' => '5']]]);
        $tenant = $this->tenant('alpha', 'Starter');
        $tenant->update(['country' => 'PK']);
        $lines = fn (string ...$amounts) => array_map(fn (string $a) => ['kind' => 'typed', 'income' => 'one_time', 'description' => 'Training', 'amount' => Money::of($a, 'USD')], $amounts);
        $invoice = $this->invoicing->issue($tenant, 'typed', 'USD', $lines('0.33', '0.33'), now());
        // 0.05775 each: rounded per line 0.06 + 0.06
        $this->assertSame(['0.6600', '0.1200', '0.7800', 'GST'], [$invoice->net, $invoice->tax, $invoice->total, $invoice->tax_name]);

        BillingProfile::create(['tenant_id' => $tenant->id, 'tax_exempt' => true]);
        $this->assertSame('0.0000', $this->invoicing->issue($tenant, 'typed', 'USD', $lines('10'), now())->tax);
        $this->assertSame('0.7800', $invoice->refresh()->total);
    }

    public function test_an_upgrade_costs_the_difference_for_the_rest_of_the_period_and_starts_when_paid(): void
    {
        $tenant = $this->paidUp();
        Carbon::setTestNow('2026-06-16 10:00:00'); // half of 30 days
        $invoice = $this->billing->change($tenant, $this->plan('Business'), BillingInterval::Monthly, $this->price('Business'));
        $this->assertSame(['-24.5000', '199.5000'], $invoice->lines->pluck('amount')->all());
        $this->assertSame('175.0000', $invoice->total);
        $this->assertSame('Starter', $this->sub($tenant)->plan->name);

        $this->pay($invoice);
        $this->assertSame(['Business', '399.0000', '2026-07-01'], [$this->sub($tenant)->plan->name, $this->sub($tenant)->amount, $this->sub($tenant)->current_period_end->toDateString()]);
        $this->at('2026-06-25 10:00:00');
        $this->assertSame('399.0000', $this->last($tenant)->total);
    }

    public function test_an_unpaid_upgrade_is_dropped_and_another_one_replaces_it(): void
    {
        $tenant = $this->paidUp();
        $first = $this->billing->change($tenant, $this->plan('Business'), BillingInterval::Monthly, $this->price('Business'));
        $second = $this->billing->change($tenant, $this->plan('Professional'), BillingInterval::Monthly, $this->price('Professional'));
        $this->assertSame(['void', 'open'], [$first->refresh()->status, $second->status]);
        $this->at('2026-06-05 10:00:00');
        $this->assertSame('void', $second->refresh()->status);
        $this->assertSame('Starter', $this->sub($tenant)->plan->name);
    }

    public function test_a_cheaper_plan_starts_with_the_next_period(): void
    {
        $tenant = $this->paidUp('Business');
        $this->assertNull($this->billing->change($tenant, $this->plan('Starter'), BillingInterval::Monthly, $this->price('Starter')));
        $this->assertSame('Business', $this->sub($tenant)->plan->name);
        $this->at('2026-06-25 10:00:00');
        $this->assertSame('49.0000', $this->last($tenant)->total);
        $this->pay($this->last($tenant));
        $this->assertSame(['Starter', '49.0000', null], [$this->sub($tenant)->plan->name, $this->sub($tenant)->amount, $this->sub($tenant)->next_plan_id]);
    }

    public function test_an_admin_downgrade_now_gives_credit_for_what_was_really_paid(): void
    {
        Coupon::create(['code' => 'HALF', 'name' => 'Half price', 'percent' => '50', 'invoices' => 1]);
        $tenant = $this->pendingTenant('alpha');
        $plan = $this->plan('Business');
        app(TenantLifecycle::class)->approve($tenant, $plan, BillingInterval::Monthly, $this->price('Business'), true);
        app(Discounts::class)->add($tenant, ' half ', 'Tester', 'USD');
        $this->billing->renewPaid($tenant, $this->sub($tenant)->current_period_end->toIso8601String(), 'bank', 'R1');
        $this->assertSame('199.5000', $this->last($tenant)->total);

        $s = $this->sub($tenant); // 15 June to 15 July
        Carbon::setTestNow($s->current_period_start->copy()->addDays(15));
        $this->billing->changeNow($tenant, $this->plan('Starter'), BillingInterval::Monthly, $this->price('Starter'), true, null);
        // Half of 199.50 comes back, half of 49 is used. Discounted money is not given back at full price.
        $this->assertSame('75.2500', Invoicing::balance($tenant, 'USD')->amount());
        $this->assertSame('Starter', $this->sub($tenant)->plan->name);
    }

    public function test_a_yearly_plan_starts_today_and_counts_the_unused_time(): void
    {
        $tenant = $this->paidUp();
        Carbon::setTestNow('2026-06-16 10:00:00');
        $invoice = $this->billing->change($tenant, $this->plan('Starter'), BillingInterval::Annual, $this->price('Starter', BillingInterval::Annual));
        $this->assertSame('465.5000', $invoice->total);
        $this->pay($invoice);
        $this->assertSame('2027-06-16', $this->sub($tenant)->current_period_end->toDateString());
        $this->assertSame('annual', $this->sub($tenant)->billing_interval->value);
    }

    public function test_coupons_count_companies_and_invoices(): void
    {
        $coupon = Coupon::create(['code' => 'TWO', 'name' => 'Two months', 'amount' => '10', 'currency' => 'USD', 'invoices' => 2, 'max_companies' => 1, 'scope' => 'plans']);
        $tenant = $this->paidUp();
        app(Discounts::class)->add($tenant, 'TWO', 'Tester', 'USD');

        foreach (['2026-06-25' => '39.0000', '2026-07-26' => '39.0000', '2026-08-26' => '49.0000'] as $day => $total) {
            $this->at("{$day} 10:00:00");
            $this->assertSame($total, $this->last($tenant)->total);
            $this->pay($this->last($tenant));
        }

        $this->assertSame(1, $coupon->refresh()->companies);
        $this->assertThrows(fn () => app(Discounts::class)->add($this->tenant('beta', 'Starter'), 'TWO', 'Tester', 'USD'), DomainRuleViolation::class);
        $this->assertThrows(fn () => app(Discounts::class)->add($tenant, 'TWO', 'Tester', 'USD'), DomainRuleViolation::class);
    }

    public function test_a_withdrawn_invoice_gives_back_money_and_coupon(): void
    {
        Coupon::create(['code' => 'ONE', 'name' => 'One', 'percent' => '10', 'invoices' => 1]);
        $tenant = $this->paidUp();
        app(Discounts::class)->add($tenant, 'ONE', 'Tester', 'USD');
        $this->at('2026-06-25 10:00:00');
        $invoice = $this->last($tenant);
        $this->pay($invoice, 'P', '20');
        $this->invoicing->void($invoice, 'Wrong');
        $this->assertSame('20.0000', Invoicing::balance($tenant, 'USD')->amount());
        // The next run writes it again, with the discount and the credit.
        $this->at('2026-06-25 11:00:00');
        $this->assertSame(['44.1000', '20.0000', '24.1000'], [$this->last($tenant)->total, $this->last($tenant)->paid, $this->last($tenant)->due()->amount()]);
    }

    public function test_refunds_stay_within_what_was_paid_and_happen_once(): void
    {
        $tenant = $this->paidUp();
        $payment = PlatformPayment::query()->firstOrFail();
        $line = $this->last($tenant)->lines->firstOrFail();
        $id = (string) Str::uuid();
        $make = fn (string $amount, string $key) => app(Refunds::class)->make($payment, [$line->id => $amount], 'Complaint', $key, 'B-1');
        $this->assertSame($make('19', $id)->id, $make('19', $id)->id);
        $this->assertSame(['19.0000', '19.0000', '19.0000'], [$payment->refresh()->refunded, $line->refresh()->refunded_net, $this->last($tenant)->refunded]);
        $this->assertThrows(fn () => $make('30.01', (string) Str::uuid()), DomainRuleViolation::class);
        $make('30', (string) Str::uuid());
        $this->assertSame('Refunded', $this->last($tenant)->state()[0]);
        // Nothing is left to be counted when the plan changes.
        $this->assertSame('0.0000', $this->billing->quote($tenant, $this->plan('Business'), BillingInterval::Monthly, $this->price('Business'))['lines'][0]['amount']->plus(Money::of('-399', 'USD'))->amount());
    }

    public function test_cancelling_withdraws_the_open_renewal(): void
    {
        $tenant = $this->paidUp();
        $this->at('2026-06-25 10:00:00');
        $this->billing->cancel($tenant, false);
        $this->assertSame('void', $this->last($tenant)->status);
        $this->at('2026-06-26 10:00:00');
        $this->assertSame(2, PlatformInvoice::query()->count());
        $this->at('2026-07-01 11:00:00');
        $this->assertSame('cancelled', $this->sub($tenant)->status->value);
    }
}
