<?php

namespace Tests\Feature;

use App\Core\Money\Money;
use App\Core\Support\Period;
use App\Modules\Finance\Books;
use App\Modules\Finance\CashDesk;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Finance\Settlements;
use App\Modules\Reports\Figures;
use App\Modules\Reports\ReportCatalogue;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\ReportWriter;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Finance;
use Tests\TestCase;

class FinanceReportTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->rates($this->tenant);
    }

    public function test_every_financial_report_and_the_dashboard_equal_the_ledger(): void
    {
        $t = $this->tenant;
        $owner = $this->owner($t);
        $lahore = $this->branch($t, 'LHE');
        $karachi = $this->branch($t, 'KHI', 'Karachi');
        $a = $this->rider($t, $lahore, 'Ali', details: ['pay_per_delivery' => '40']);
        $b = $this->rider($t, $karachi, 'Bina');
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $other = $this->merchant($t, ['billing_type' => 'account', 'business_name' => 'Zebra Shoes']);
        $account = fn ($m, $cod) => ['merchant' => $m->ulid, 'payment_method' => 'account', 'cod_amount' => $cod];

        $settled = $this->cashOf($t, $lahore, $a, $account($merchant, '3000'));
        $this->delivered($t, $karachi, $b, $account($other, '1200'));
        $this->delivered($t, $lahore, $a, ['payment_method' => 'receiver_pays', 'cod_amount' => '0']);
        $this->scanIn($t, $karachi, $this->book($t, $karachi, $account($other, '0')));
        $this->book($t, $lahore, $account($merchant, '650'));
        $this->in($t, function () use ($owner, $merchant, $other, $settled, $lahore, $karachi) {
            $s = app(Settlements::class)->prepare($owner, $merchant, 'PKR', ['collections' => [$settled->ulid], 'charges' => true], $this->id());
            app(Settlements::class)->approve($this->staffIn('finance_manager'), $s);
            $invoice = app(Invoicing::class)->issue($other, 'PKR', $owner);
            app(Invoicing::class)->note($owner, $invoice, 'credit_note', '100', 'Late', $this->id());
            app(CashDesk::class)->send($owner, $lahore, $karachi, $this->pkr('500'), null, null, $this->id());
            app(Books::class)->spend($owner, LedgerAccount::query()->where('code', '5100')->sole(), $lahore, null, $lahore, ['description' => 'Fuel', 'spent_on' => now('Asia/Karachi')->toDateString(), 'currency' => 'PKR', 'net' => '100', 'tax' => '16'], $this->id());
        });

        $this->in($t, function () use ($owner) {
            $filters = new ReportFilters($owner, Period::lastDays(30));
            $reports = ReportCatalogue::for($owner);
            $ledger = function (string $purposes, string $sql): Money {
                return Money::of((string) DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')->where('l.tenant_id', $this->tenant->id)->whereIn('a.purpose', explode(',', $purposes))->sum(DB::raw($sql)), 'PKR');
            };
            $sum = function (string $report, string $column) use ($reports, $filters): Money {
                return collect(iterator_to_array((fn () => yield from $reports[$report]->rows($filters))(), false))->reduce(fn (Money $s, $row) => $s->plus($row[$column]), Money::zero('PKR'));
            };
            $same = fn (Money $expected, string $report, string $column) => $this->assertSame($expected->format(), $sum($report, $column)->format(), "{$report}.{$column}");

            $this->assertSame('PKR 4,200.00', $sum('cod-collection', 'cod')->format());
            $same($ledger('cod_payable', 'l.credit - l.debit'), 'cod-outstanding', 'open');
            $same($ledger('settlements_payable', 'l.credit - l.debit'), 'cod-outstanding', 'approved');
            $same($ledger('cod_payable', 'l.debit'), 'cod-settlements', 'gross');
            $same($ledger('rider_cash', 'l.debit - l.credit'), 'rider-cash', 'after');
            $same($ledger('rider_cash', 'l.credit'), 'rider-cash', 'handed');
            $same($ledger('branch_cash', 'l.debit - l.credit'), 'branch-cash', 'after');
            $same($ledger('cash_in_transit', 'l.debit - l.credit'), 'branch-cash', 'moving');
            $same($ledger('branch_cash,bank', 'l.debit'), 'cash-book', 'in');
            $same($ledger('branch_cash,bank', 'l.credit'), 'cash-book', 'out');
            $same($ledger('shipping_income,return_income,other_income', 'l.credit - l.debit'), 'revenue-branches', 'total');
            $same($ledger('shipping_income,return_income,other_income', 'l.credit - l.debit'), 'revenue-services', 'total');
            $same($ledger('tax_payable', 'l.credit - l.debit'), 'tax', 'owed');
            $this->assertSame('PKR 16.00', $sum('tax', 'paid')->format());
            $same($ledger('receivables', 'l.debit - l.credit'), 'outstanding', 'invoiced');
            $same($ledger('receivables', 'l.debit - l.credit'), 'outstanding', 'current');
            $same($ledger('uninvoiced', 'l.debit - l.credit'), 'outstanding', 'uninvoiced');
            $this->assertSame('PKR 180.00', $sum('expenses', 'amount')->format());
            $this->assertSame($sum('trial-balance', 'debit')->format(), $sum('trial-balance', 'credit')->format());
            $this->assertSame($sum('revenue-branches', 'total')->minus($sum('expenses', 'amount'))->format(), $reports['profit']->summary($filters)['Profit']);
            $this->assertSame('Right', $reports['financial-audit']->summary($filters)['Check of the ledger']);
            $this->assertSame(4, (int) collect($reports['revenue-branches']->rows($filters))->sum('shipments'));

            // The dashboard shows the same totals.
            $money = collect(app(Figures::class)->money($filters))->pluck('value', 'label');
            $this->assertSame('PKR 4,200.00', $money['COD collected']);
            $this->assertSame($sum('cod-outstanding', 'total')->format(), $money['COD owed to merchants']);
            $this->assertSame(['PKR 650.00', 'PKR 650.00'], [$sum('cod-outstanding', 'expected')->format(), $money['COD to be collected']]);
            $this->assertSame($sum('outstanding', 'total')->format(), $money['Merchants owe']);
            $this->assertSame($sum('revenue-branches', 'total')->format(), $money['Income']);

            // Every page and every file has the same number of rows as the report counts.
            foreach ($reports as $key => $report) {
                if (! str_contains($report::class, 'Money')) {
                    continue;
                }
                $this->assertCount(min(50, $report->count($filters)), $report->page($filters, 1, 50), $key);
                foreach (['csv', 'pdf'] as $format) {
                    $path = (string) tempnam(sys_get_temp_dir(), 'r');
                    $this->assertSame($report->count($filters), app(ReportWriter::class)->write($report, $filters, $format, $path), $key);
                    @unlink($path);
                }
            }
        });
        $this->signIn($t, $owner)->get($this->url($t))->assertOk()->assertSee('Money in the last')->assertSee('4,200.00');
        $this->get($this->url($t, '/app/reports'))->assertOk()->assertSee('Trial balance');

        foreach (['cod-collection', 'profit', 'cash-book', 'financial-audit', 'outstanding'] as $key) {
            $this->get($this->url($t, "/app/reports/{$key}"))->assertOk();
        }
    }

    public function test_a_branch_sees_its_own_cash_and_no_report_about_the_whole_company(): void
    {
        $t = $this->tenant;
        $lahore = $this->branch($t, 'LHE');
        $karachi = $this->branch($t, 'KHI', 'Karachi');
        $this->cashOf($t, $lahore, $this->rider($t, $lahore, 'Ali'), ['cod_amount' => '700']);
        $cashier = $this->staff($t, 'cashier', 'Cashier');
        $this->assign($t, $cashier, [$karachi->ulid => 'branch']);

        $this->in($t, function () use ($cashier) {
            $reports = ReportCatalogue::for($cashier);
            $this->assertEqualsCanonicalizing(['cod-collection', 'rider-cash', 'branch-cash', 'invoices', 'outstanding'], array_keys(array_filter($reports, fn ($r) => str_contains($r::class, 'Money'))));
            $filters = new ReportFilters($cashier, Period::lastDays(30));
            foreach (['cod-collection', 'rider-cash', 'branch-cash'] as $key) {
                $this->assertSame(0, $reports[$key]->count($filters), $key);
            }
        });
        $this->signIn($t, $cashier)->get($this->url($t, '/app/reports/profit'))->assertNotFound();
        $this->get($this->url($t, '/app/reports/branch-cash'))->assertOk()->assertDontSee('700.00');
    }

    public function test_invoices_of_a_finished_period_are_made_once_however_often_the_scheduler_runs(): void
    {
        $t = $this->tenant;
        $branch = $this->branch($t, 'LHE');
        $this->travelTo('2027-02-10 09:00:00');
        $weekly = $this->merchant($t, ['billing_type' => 'account']);
        $monthly = $this->merchant($t, ['billing_type' => 'account', 'business_name' => 'Monthly']);
        $hand = $this->merchant($t, ['billing_type' => 'account', 'business_name' => 'By hand']);
        $this->in($t, function () use ($weekly, $monthly, $hand) {
            $weekly->update(['billing_cycle' => 'weekly']);
            $monthly->update(['billing_cycle' => 'monthly']);
            $hand->update(['billing_cycle' => 'manual']);
        });
        $charge = fn ($m) => $this->scanIn($t, $branch, $this->book($t, $branch, ['merchant' => $m->ulid, 'payment_method' => 'account']));
        array_map($charge, [$weekly, $weekly, $monthly, $hand]);
        $count = fn () => $this->in($t, fn () => Invoice::query()->count());

        $this->artisan('finance:invoice')->assertSuccessful();
        $this->assertSame(0, $count(), 'the week is not over');
        // Monday 00:30 in Karachi is still Sunday in UTC.
        $this->travelTo('2027-02-14 19:30:00');
        $charge($weekly);
        $this->artisan('finance:invoice')->assertSuccessful();
        $this->artisan('finance:invoice')->assertSuccessful();
        $this->assertSame(1, $count());
        $invoice = $this->in($t, fn () => Invoice::query()->withCount('items')->sole());
        $this->assertSame([$weekly->id, 2, '2027-W06', '2027-02-15', '2027-03-01'], [$invoice->merchant_id, $invoice->items_count, $invoice->period_key, $invoice->issued_on->toDateString(), $invoice->due_on->toDateString()]);
        $this->travelTo('2027-03-01 06:00:00');
        $this->artisan('finance:invoice');
        $this->artisan('finance:invoice');
        $this->assertSame(3, $count(), 'the next week and the month');
        $this->assertSame(1, $this->in($t, fn () => MerchantCharge::query()->whereNull('invoice_id')->count()), 'the one billed by hand waits');
        $this->assertBooksRight($t);
    }

    public function test_companies_from_before_the_ledger_get_their_accounts_and_keep_their_currency(): void
    {
        $t = $this->tenant;
        $branch = $this->branch($t, 'LHE');
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $this->scanIn($t, $branch, $this->book($t, $branch, ['merchant' => $merchant->ulid, 'payment_method' => 'account']));

        // As it was before: shipments, but no accounts.
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['journal_lines', 'journal_entries', 'ledger_balances', 'ledger_heads', 'ledger_accounts', 'merchant_charges', 'finance_settings'] as $table) {
            DB::table($table)->where('tenant_id', $t->id)->delete();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        app()->forgetScopedInstances();

        $this->artisan('finance:install')->assertSuccessful();
        $this->artisan('finance:install')->assertSuccessful();
        $this->assertSame('436.45', $this->holds($t, 'uninvoiced'));
        $this->assertBooksRight($t);
        $this->signIn($t, $this->owner($t))->put($this->url($t, '/app/settings/regional'), ['currency' => 'USD', 'timezone' => 'Asia/Karachi', 'locale' => 'en'])->assertSessionHasErrors('currency');
        $this->assertSame('PKR', $t->refresh()->currency);
    }

    private function staffIn(string $role)
    {
        return $this->staff($this->tenant, $role, 'Manager');
    }
}
