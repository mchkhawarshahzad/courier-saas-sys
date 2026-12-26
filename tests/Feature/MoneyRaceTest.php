<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Payout;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Settlements;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use App\Modules\Partners\Partners;
use App\Modules\Partners\PartnerStatements;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Claims;
use App\Modules\Support\Tickets;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Finance;
use Tests\Support\Races;
use Tests\TestCase;

/** Several people, or one person twice, press the same money button at the same moment. */
class MoneyRaceTest extends TestCase
{
    use DatabaseTruncation, Finance, Races;

    private Tenant $tenant;

    private Branch $branch;

    private Rider $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant('race');
        $this->owner($this->tenant); // the first person acts in every worker
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->rider = $this->rider($this->tenant, $this->branch);
    }

    private function together(string $do, bool $same = false, int $workers = 4): array
    {
        $results = $this->race($workers, 'money', $this->tenant, ['RACE_DO' => $do, ...($same ? ['RACE_SAME' => '1'] : [])]);
        app()->forgetScopedInstances();
        ksort($results);

        return $results;
    }

    private function count_(string $model): int
    {
        return $this->in($this->tenant, fn () => $model::query()->count());
    }

    public function test_cash_is_handed_in_counted_settled_and_paid_once(): void
    {
        $t = $this->tenant;
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $this->delivered($t, $this->branch, $this->rider, ['merchant' => $merchant->ulid, 'payment_method' => 'account', 'cod_amount' => '3000']);

        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('hand-in'));
        $this->assertSame(1, $this->count_(CashTransfer::class));
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('count'));
        $this->assertSame('3000.00', $this->holds($t, 'branch_cash'));
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('settle'));
        $this->assertSame(1, $this->count_(Settlement::class));
        $this->in($t, fn () => app(Settlements::class)->approve($this->staff($t, 'finance_manager'), Settlement::query()->sole()));
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('pay-out'));
        $this->assertSame(1, $this->count_(Payout::class));
        $this->assertHolds(['settlements_payable' => '0.00', 'cod_payable' => '0.00', 'uninvoiced' => '0.00', 'receivables' => '0.00'], $t);
    }

    public function test_commissions_go_into_one_statement_that_is_paid_once(): void
    {
        $t = $this->tenant;
        $this->in($t, function () use ($t) {
            $partner = app(Partners::class)->save(new Partner(['kind' => 'franchise']), ['code' => 'FR', 'name' => 'Franchise', 'is_active' => true], [$this->branch->ulid]);
            app(Partners::class)->agree($this->owner($t), $partner, ['number' => 'A-1', 'starts_on' => '2020-01-01', 'ends_on' => null, 'note' => null], [['event' => 'delivery', 'service_type_id' => null, 'type' => 'fixed', 'value' => '45']], null);
        });
        $this->delivered($t, $this->branch, $this->rider);
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('partner-prepare'));
        $this->assertSame(1, $this->count_(PartnerStatement::class));
        $this->in($t, fn () => app(PartnerStatements::class)->approve($this->staff($t, 'finance_manager'), PartnerStatement::query()->sole()));
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('partner-pay'));
        $this->assertBooksRight($t);
    }

    public function test_a_parcel_is_given_to_one_carrier_only(): void
    {
        $t = $this->tenant;
        $this->in($t, fn () => CarrierAccount::create(['carrier' => 'manual', 'name' => 'Local', 'credentials' => [], 'is_active' => true]));
        $this->ready($t, $this->branch, ['merchant' => $this->merchant($t)->ulid]);
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('hand-to-carrier'));
        $this->assertSame(1, $this->count_(CarrierShipment::class));
    }

    public function test_a_claim_is_paid_once(): void
    {
        $t = $this->tenant;
        $s = $this->ready($t, $this->branch, ['merchant' => $this->merchant($t)->ulid]);
        $this->in($t, function () use ($t, $s) {
            $owner = $this->owner($t);
            $ticket = app(Tickets::class)->open(['topic' => 'complaint', 'subject' => 'Gone', 'body' => 'Gone', 'source' => 'staff', 'name' => 'Juniper Home', 'merchant_id' => $s->merchant_id], null, $s, $owner);
            app(Claims::class)->approve(app(Claims::class)->submit($ticket, $owner, 'loss', '700', 'Gone'), $owner, '700', null);
        });
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('claim-pay'));
        $this->assertHolds(['claims' => '700.00', 'merchant_credit' => '700.00'], $t);
    }

    public function test_one_submission_sent_four_times_posts_once(): void
    {
        $t = $this->tenant;
        $this->merchant($t, ['billing_type' => 'prepaid']);
        $this->delivered($t, $this->branch, $this->rider, ['cod_amount' => '500']);

        $this->assertSame(['ok' => 4], $this->together('hand-in', same: true));
        $this->assertSame(1, $this->count_(CashTransfer::class));
        $this->assertSame(['ok' => 4], $this->together('payment', same: true));
        $this->assertSame(1, $this->count_(Payment::class));
        $this->assertSame('1000.00', $this->holds($t, 'merchant_credit'));
        // Two people pay the same credit back: it is there once.
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('refund'));
        $this->assertHolds(['merchant_credit' => '0.00', 'branch_cash' => '494.45'], $t);
    }

    public function test_a_charge_is_invoiced_once(): void
    {
        $t = $this->tenant;
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $charge = fn () => $this->scanIn($t, $this->branch, $this->book($t, $this->branch, ['merchant' => $merchant->ulid, 'payment_method' => 'account']));
        $charge();
        $this->assertSame(['ok' => 1, 'refused' => 3], $this->together('invoice'));
        $this->assertSame(1, $this->count_(Invoice::class));

        $this->in($t, fn () => $merchant->update(['billing_cycle' => 'weekly']));
        $charge();
        DB::table('merchant_charges')->whereNull('invoice_id')->update(['charged_on' => now()->subDays(10)->toDateString()]);
        $this->assertSame(['ok' => 4], $this->together('schedule'));
        $this->assertSame(2, $this->count_(Invoice::class));
        $this->assertBooksRight($t);
    }

    public function test_limits_and_prepaid_balances_hold_under_parallel_bookings(): void
    {
        $t = $this->tenant;
        $book = function (array $merchant) use ($t): array {
            $input = $this->bookingInput($t, $this->branch, ['merchant' => $merchant['ulid'], 'payment_method' => 'account']);
            $results = $this->race(5, 'book', $t, ['RACE_INPUT' => json_encode($input), 'RACE_TAG' => $merchant['ulid']]);
            app()->forgetScopedInstances();
            ksort($results);

            return $results;
        };
        // One booking costs 436.45.
        $limited = $this->merchant($t, ['billing_type' => 'account']);
        $this->in($t, fn () => $limited->update(['credit_limit' => '900']));
        $this->assertSame(['ok' => 2, 'refused' => 3], $book(['ulid' => $limited->ulid]));
        $prepaid = $this->merchant($t, ['billing_type' => 'prepaid', 'business_name' => 'Prepaid']);
        $this->pays($t, $prepaid, '1400', $this->branch);
        $this->assertSame(['ok' => 3, 'refused' => 2], $book(['ulid' => $prepaid->ulid]));
        $this->assertSame(5, $this->count_(Shipment::class));
        $this->assertHolds(['reserved' => '1309.35', 'merchant_credit' => '90.65'], $t);
    }
}
