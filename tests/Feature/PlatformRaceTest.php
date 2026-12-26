<?php

namespace Tests\Feature;

use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\CreditEntry;
use App\Modules\Billing\Models\CreditUse;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Models\TenantCoupon;
use App\Modules\Billing\Models\UsageRecord;
use App\Modules\Billing\ShipmentCredits;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Network;
use Tests\Support\Races;
use Tests\TestCase;

/** What companies pay the platform, when things arrive at the same moment. */
class PlatformRaceTest extends TestCase
{
    use DatabaseTruncation, Network, Races;

    private Tenant $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->t = $this->tenant('race', 'Starter');
        $this->owner($this->t);
        $this->context()->enterPlatform();
    }

    private function together(string $do, int $workers = 4, array $companies = []): array
    {
        $results = $this->race($workers, 'platform', $this->t, ['RACE_DO' => $do, 'RACE_COMPANIES' => json_encode($companies)]);
        ksort($results);

        return $results;
    }

    public function test_one_payment_that_is_reported_four_times_at_once_counts_once(): void
    {
        $end = Subscription::query()->where('tenant_id', $this->t->id)->value('current_period_end');
        $this->assertSame(['ok' => 4], $this->together('report'));
        $this->assertSame([1, 0], [PlatformPayment::query()->count(), CreditEntry::query()->count()]);
        $this->assertSame('paid', PlatformInvoice::query()->sole()->getRawOriginal('status'));
        $paid = Subscription::query()->where('tenant_id', $this->t->id)->value('current_period_end');
        $this->assertLessThanOrEqual(1, (int) round($end->diffInMonths($paid)), 'The payment moves the period once at most.');
    }

    public function test_two_admins_record_a_transfer_at_once(): void
    {
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('record'));
        $this->assertSame(1, PlatformPayment::query()->count());
    }

    public function test_a_code_is_not_used_more_often_than_allowed(): void
    {
        $coupon = Coupon::create(['code' => 'FEW', 'name' => 'Few', 'percent' => '10', 'max_companies' => 2]);
        $companies = [$this->t->id, ...array_map(fn ($n) => $this->tenant($n, 'Starter')->id, ['two', 'three'])];
        $this->assertSame(['ok' => 2, 'refused' => 4], $this->together('coupon', 6, $companies));
        $this->assertSame([2, 2, 2], [$coupon->fresh()->companies, TenantCoupon::query()->count(), TenantCoupon::query()->distinct()->count('tenant_id')]);
    }

    public function test_parallel_bookings_use_the_plan_then_credits_then_pay_and_then_stop(): void
    {
        $t = $this->t;
        $branch = $this->branch($t, 'LHE');
        $this->rates($t);
        app(CompanyBilling::class)->record(PlatformInvoice::query()->sole(), 'bank', 'T-1');
        DB::table('tenant_feature_overrides')->insert(['tenant_id' => $t->id, 'feature_key' => 'monthly_shipments', 'value' => 1, 'reason' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        $this->context()->runAsPlatform(function () use ($t) {
            app(ShipmentCredits::class)->grant($t, 2, null, note: 'Race');
            $addon = Addon::create(['name' => 'Beyond', 'kind' => 'metered', 'feature_key' => 'monthly_shipments', 'monthly_cap' => 2, 'is_public' => true, 'is_active' => true]);
            $addon->prices()->create(['currency' => 'USD', 'price_type' => 'usage', 'amount' => '0.25']);
            app(CompanyBilling::class)->buy($t, $addon, null, 1);
        });
        $results = $this->race(8, 'book', $t, ['RACE_INPUT' => json_encode($this->bookingInput($t, $branch))]);
        ksort($results);
        $this->assertSame(['ok' => 5, 'refused' => 3], $results);
        $this->context()->enterPlatform();
        $this->assertSame([5, 0, 2], [DB::table('shipments')->count(), app(ShipmentCredits::class)->balance($t), UsageRecord::query()->count()]);
        $this->assertSame([1, 0], CreditUse::query()->where('type', 'use')->orderBy('id')->pluck('balance_after')->all());
        $this->assertSame(5, DB::table('shipments')->distinct()->count('tracking_no'));
    }

    public function test_the_first_bookings_of_a_month_do_not_block_each_other(): void
    {
        $branch = $this->branch($this->t, 'LHE');
        $this->rates($this->t);
        $this->assertSame(0, DB::table('usage_counters')->where('feature', 'monthly_shipments')->count());
        $this->assertSame(['ok' => 8], $this->race(8, 'book', $this->t, ['RACE_INPUT' => json_encode($this->bookingInput($this->t, $branch))]));
        $this->assertSame(8, (int) DB::table('usage_counters')->where('feature', 'monthly_shipments')->value('used'));
    }

    public function test_credits_are_not_taken_below_zero(): void
    {
        $this->context()->runAsPlatform(fn () => app(ShipmentCredits::class)->grant($this->t, 5, null, note: 'Race'));
        $this->assertSame(['ok' => 2, 'refused' => 2], $this->together('take'));
        $this->assertSame(1, app(ShipmentCredits::class)->balance($this->t));
    }
}
