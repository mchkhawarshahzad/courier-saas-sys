<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Notifications\SubscriptionNotice;
use App\Modules\Billing\RecurringRevenue;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Platform\TenantLifecycle;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private SubscriptionManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-01-31 10:00:00');
        $this->platformReady();
        $this->manager = app(SubscriptionManager::class);
        $this->context()->enterPlatform();
    }

    private function sub(Tenant $tenant): Subscription
    {
        return Subscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
    }

    private function advanceTo(string $time): void
    {
        Carbon::setTestNow($time);
        $this->artisan('subscriptions:advance')->assertSuccessful();
    }

    public function test_trial_then_grace_then_expiry(): void
    {
        $tenant = $this->tenant('alpha', 'Starter', trial: true);
        $this->assertSame('trialing', $this->sub($tenant)->status->value);

        $this->advanceTo('2026-02-14 09:59:59');
        $this->assertSame('trialing', $this->sub($tenant)->status->value);
        $this->advanceTo('2026-02-14 10:00:00');
        $this->assertSame('grace', $this->sub($tenant)->status->value);
        $this->advanceTo('2026-02-21 10:00:00');
        $this->assertSame('expired', $this->sub($tenant)->status->value);
    }

    public function test_a_long_outage_is_caught_up_with_the_right_dates(): void
    {
        $tenant = $this->tenant('alpha', 'Starter', trial: true);
        $this->advanceTo('2026-06-01 00:00:00');
        $sub = $this->sub($tenant);
        $this->assertSame(['expired', '2026-02-21 10:00:00'], [$sub->status->value, $sub->ended_at->toDateTimeString()]);
        $this->assertSame(['trial_started', 'grace_started', 'expired'], $sub->events()->reorder('id')->pluck('event')->all());
    }

    public function test_an_expired_company_reaches_only_the_subscription_page(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->context()->forget();
        $this->signIn($tenant, $this->owner($tenant));
        $this->context()->enterPlatform();
        $this->advanceTo('2026-04-01 00:00:00');
        $this->context()->forget();

        foreach (['/app', '/app/staff', '/app/settings', '/app/audit', '/app/search?q=owner'] as $path) {
            $this->call_('get', $this->url($tenant, $path))->assertRedirect($this->url($tenant, '/app/subscription'));
        }
        $this->call_('get', $this->url($tenant, '/app/subscription'))->assertOk()->assertSee('Your subscription has ended');
        $this->call_('get', $this->url($tenant, '/app/profile'))->assertOk();
    }

    public function test_renewal_continues_without_a_gap_and_only_once(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $sub = $this->sub($tenant);
        $seen = $sub->current_period_end->toIso8601String();
        $this->assertSame('2026-02-28 10:00:00', $sub->current_period_end->toDateTimeString());

        $renewed = $this->manager->renew($sub, $seen, 'BT-1');
        $this->assertSame('2026-03-28 10:00:00', $renewed->current_period_end->toDateTimeString());

        try {
            $this->manager->renew($sub, $seen, 'BT-1');
            $this->fail('The same renewal was recorded twice.');
        } catch (DomainRuleViolation) {
            $this->assertSame('2026-03-28 10:00:00', $this->sub($tenant)->current_period_end->toDateTimeString());
        }
    }

    public function test_renewal_in_grace_starts_at_the_old_end_and_after_expiry_today(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->advanceTo('2026-03-02 00:00:00');
        $sub = $this->sub($tenant);
        $this->assertSame('grace', $sub->status->value);
        $this->assertSame('2026-02-28 10:00:00', $this->manager->renew($sub, $sub->current_period_end->toIso8601String(), 'A')->current_period_start->toDateTimeString());

        $this->advanceTo('2026-08-01 12:00:00');
        $sub = $this->sub($tenant);
        $this->assertSame('expired', $sub->status->value);
        $sub = $this->manager->renew($sub, $sub->current_period_end->toIso8601String(), 'B');
        $this->assertSame(['active', '2026-08-01 12:00:00', null], [$sub->status->value, $sub->current_period_start->toDateTimeString(), $sub->ended_at]);
    }

    public function test_cancel_at_period_end_and_withdrawal(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->manager->cancel($this->sub($tenant), immediately: false);
        $this->manager->keep($this->sub($tenant));
        $this->assertFalse($this->sub($tenant)->cancel_at_period_end);
        $this->manager->cancel($this->sub($tenant), immediately: false);
        $this->advanceTo('2026-02-28 10:00:00');
        $this->assertSame('cancelled', $this->sub($tenant)->status->value);

        $this->expectException(DomainRuleViolation::class);
        $this->manager->cancel($this->sub($tenant), immediately: true);
    }

    public function test_free_plans_roll_over_but_a_free_trial_ends(): void
    {
        $free = $this->tenant('free', 'Free trial', trial: false);
        $trial = $this->tenant('trial', 'Free trial', trial: true);
        $this->advanceTo('2026-04-15 00:00:00');
        $this->assertSame('active', $this->sub($free)->status->value);
        $this->assertTrue($this->sub($free)->current_period_end->isFuture());
        $this->assertSame('expired', $this->sub($trial)->status->value);
    }

    public function test_owners_are_reminded_once_per_threshold(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $owner = $this->owner($tenant);
        $count = fn () => Notification::sent($owner, SubscriptionNotice::class)->count();

        foreach ([['2026-02-20 00:00:00', 0], ['2026-02-22 00:00:00', 1], ['2026-02-22 01:00:00', 1], ['2026-02-25 12:00:00', 2], ['2026-02-26 00:00:00', 2], ['2026-02-28 00:00:00', 3], ['2026-02-28 11:00:00', 4]] as [$time, $expected]) {
            $this->advanceTo($time);
            $this->assertSame($expected, $count(), "after {$time}");
        }
    }

    public function test_changing_a_plan_does_not_change_what_customers_agreed_to_pay(): void
    {
        $tenant = $this->tenant('alpha', 'Starter');
        $this->plan('Starter')->prices()->update(['amount' => '999']);
        $this->assertSame('49.0000', $this->sub($tenant)->amount);
    }

    public function test_recurring_revenue_per_currency(): void
    {
        $this->tenant('one', 'Starter');                                   // 49 / month
        $this->tenant('trial', 'Business', trial: true);                    // not counted
        $annual = $this->tenant('two', 'Professional');
        $this->manager->changePlan($this->sub($annual), $this->plan(), BillingInterval::Annual, Money::of('1490', 'USD'));
        $euro = $this->tenant('three', 'Starter');
        $this->manager->changePlan($this->sub($euro), $this->plan('Starter'), BillingInterval::Monthly, Money::of('45.50', 'EUR'));
        $suspended = $this->tenant('four', 'Business');
        app(TenantLifecycle::class)->suspend($suspended, 'x');

        $revenue = app(RecurringRevenue::class)->byCurrency();
        $this->assertSame(['EUR', 'USD'], array_keys($revenue));
        $this->assertSame('2078.0000', $revenue['USD']['arr']->amount());   // 49 × 12 + 1490
        $this->assertSame('173.1667', $revenue['USD']['mrr']->amount());
        $this->assertSame('546.0000', $revenue['EUR']['arr']->amount());
        $this->assertSame(['Professional', 'Starter'], array_column(app(RecurringRevenue::class)->byPlan('USD'), 'plan'));
    }

    public function test_history_cannot_be_rewritten(): void
    {
        $event = $this->sub($this->tenant())->events()->first();
        $this->expectException(LogicException::class);
        $event->update(['amount' => 0]);
    }

    public function test_admin_actions_through_the_panel(): void
    {
        $tenant = $this->tenant('alpha', 'Starter', trial: true);
        $this->context()->forget();
        $this->signInAdmin($this->admin());
        $url = $this->adminUrl("/companies/{$tenant->ulid}/subscription");
        $this->call_('post', $url, ['action' => 'extend', 'days' => 7])->assertSessionHas('status');
        $this->call_('post', $url, ['action' => 'extend', 'days' => 500])->assertSessionHasErrors('days');
        $this->call_('post', $url, ['action' => 'change', 'plan' => $this->plan('Business')->ulid, 'interval' => 'annual', 'currency' => 'USD', 'amount' => '3500.25', 'note' => 'Agreed discount'])->assertSessionHas('status');
        $this->call_('post', $url, ['action' => 'change', 'plan' => $this->plan('Business')->ulid, 'interval' => 'annual', 'currency' => 'USD', 'amount' => '-1'])->assertSessionHasErrors('amount');
        $this->context()->enterPlatform();
        $end = $this->sub($tenant)->current_period_end;
        $this->assertSame('2026-02-21 10:00:00', $end->toDateTimeString());
        $this->context()->forget();
        $this->call_('post', $url, ['action' => 'renew', 'expected_period_end' => $end->toIso8601String()])->assertSessionHasErrors('reference');
        $this->call_('post', $url, ['action' => 'renew', 'expected_period_end' => $end->toIso8601String(), 'reference' => 'BT-9'])->assertSessionHas('status');
        $this->call_('post', $url, ['action' => 'renew', 'expected_period_end' => $end->toIso8601String(), 'reference' => 'BT-9'])->assertSessionHas('error');
        $this->context()->enterPlatform();
        $sub = $this->sub($tenant);
        $this->assertSame(['active', '3500.2500', 'BT-9'], [$sub->status->value, $sub->amount, PlatformPayment::query()->sole()->reference]);
    }
}
