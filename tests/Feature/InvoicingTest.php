<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Books;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Payments;
use App\Modules\Finance\Payouts;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Finance;
use Tests\TestCase;

/** Invoices, payments, prepaid balances, credit limits and expenses. */
class InvoicingTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        // One parcel costs 376.25 + 16 % tax 60.20 = 436.45.
    }

    public function test_charges_are_invoiced_once_and_notes_correct_them(): void
    {
        [$t, $b, $owner] = [$this->tenant, $this->branch, $this->owner($this->tenant)];
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $by = ['merchant' => $merchant->ulid, 'payment_method' => 'account'];
        [$one, $two] = [$this->ready($t, $b, $by), $this->ready($t, $b, $by)];
        $issue = fn (array $o = []) => $this->in($t, fn () => app(Invoicing::class)->issue($merchant, 'PKR', $owner, $o)?->load('items'));
        $invoice = $issue();
        $this->assertSame(['752.5000', '120.4000', '872.9000', 2], [$invoice->net, $invoice->tax, $invoice->total, $invoice->items->count()]);
        $this->assertNull($issue());
        $this->assertHolds(['uninvoiced' => '0.00', 'receivables' => '872.90'], $t, 'issued');

        // Part payment, then too much: the rest is credit and pays the next invoice.
        $this->pays($t, $merchant, '500', $b);
        $this->assertSame(['Partly paid', 'warn'], $this->in($t, fn () => $invoice->refresh()->state()));
        $big = $this->pays($t, $merchant, '600', $b);
        $this->assertHolds(['receivables' => '0.00', 'merchant_credit' => '227.10', 'branch_cash' => '1100.00'], $t, 'overpaid');
        $this->ready($t, $b, $by);
        $next = $issue();
        $this->assertSame('227.1000', $next->settled);

        // A bounced payment opens the invoices again.
        $this->in($t, fn () => app(Payments::class)->reverse($owner, $big, 'Bounced'));
        $this->assertHolds(['receivables' => '809.35', 'merchant_credit' => '0.00', 'branch_cash' => '500.00'], $t, 'bounced');
        $this->refused('reversed already', $t, fn () => app(Payments::class)->reverse($owner, $big, 'x'));

        // A cancelled shipment on an invoice gives a credit note; what was paid becomes credit.
        $this->move($t, $one, 'on_hold');
        $this->move($t, $one, 'cancelled');
        $credit = $this->in($t, fn () => Invoice::query()->where('kind', 'credit_note')->sole());
        $this->assertSame(['436.4500', $invoice->id], [$credit->total, $credit->relates_to_id]);
        $this->assertHolds(['receivables' => '436.45', 'merchant_credit' => '63.55', 'shipping_income' => '752.50', 'tax_payable' => '120.40'], $t, 'credited');

        $note = fn (string $kind, string $amount) => $this->in($t, fn () => app(Invoicing::class)->note($owner, $next, $kind, $amount, 'Agreed by phone', $this->id()));
        $note('debit_note', '116');
        $this->assertHolds(['receivables' => '552.45', 'other_income' => '100.00', 'tax_payable' => '136.40'], $t, 'debit note');
        $note('credit_note', '36.45');
        $this->assertHolds(['receivables' => '516.00'], $t, 'credit note');
        $this->refused('cannot exceed', $t, fn () => $note('credit_note', '500'));
        $this->assertSame(2, $this->in($t, fn () => Invoice::query()->where('kind', 'invoice')->count()));
        $this->assertSame(['INV', 'INV', 'CRN', 'DBN', 'CRN'], $this->in($t, fn () => Invoice::query()->orderBy('id')->pluck('number')->map(fn ($n) => substr($n, 0, 3))->all()));
        $this->expectException(\LogicException::class);
        $this->in($t, fn () => $invoice->update(['total' => '1']));
    }

    public function test_a_prepaid_balance_is_reserved_used_and_given_back(): void
    {
        [$t, $b, $owner] = [$this->tenant, $this->branch, $this->owner($this->tenant)];
        $merchant = $this->merchant($t, ['billing_type' => 'prepaid']);
        $by = ['merchant' => $merchant->ulid, 'payment_method' => 'account'];
        $this->refused('prepaid balance does not cover', $t, fn () => $this->book($t, $b, $by));
        $this->pays($t, $merchant, '1000', $b);
        $one = $this->book($t, $b, $by);
        $two = $this->book($t, $b, $by);
        $this->assertHolds(['merchant_credit' => '127.10', 'reserved' => '872.90', 'shipping_income' => '0.00'], $t, 'reserved');
        $this->refused('prepaid balance does not cover', $t, fn () => $this->book($t, $b, $by));
        $this->scanIn($t, $b, $one);
        $this->assertHolds(['merchant_credit' => '127.10', 'reserved' => '436.45', 'shipping_income' => '376.25'], $t, 'used');
        $this->move($t, $two, 'cancelled');
        $this->assertHolds(['merchant_credit' => '563.55', 'reserved' => '0.00'], $t, 'released');
        // Reopened, it is reserved again.
        $this->in($t, fn () => app(StatusMachine::class)->correct($two->refresh(), $owner, 'x', $this->id()));
        $this->assertHolds(['merchant_credit' => '127.10', 'reserved' => '436.45'], $t, 'reopened');
        $this->move($t, $two, 'cancelled');

        // Its invoice is paid already.
        $invoice = $this->in($t, fn () => app(Invoicing::class)->issue($merchant, 'PKR', $owner));
        $this->assertSame('Paid', $this->in($t, fn () => $invoice->state()[0]));
        $this->assertHolds(['receivables' => '0.00', 'merchant_credit' => '563.55'], $t, 'invoiced');

        $this->refused('does not cover', $t, fn () => app(Payouts::class)->refund($owner, $merchant, $this->pkr('600'), $b, null, $this->id()));
        $this->in($t, fn () => app(Payouts::class)->refund($owner, $merchant, $this->pkr('563.55'), $b, null, $this->id()));
        $this->assertHolds(['merchant_credit' => '0.00', 'branch_cash' => '436.45'], $t, 'refunded');
    }

    public function test_the_credit_limit_counts_everything_that_is_open(): void
    {
        [$t, $b, $owner] = [$this->tenant, $this->branch, $this->owner($this->tenant)];
        $merchant = $this->merchant($t, ['billing_type' => 'account', 'credit_limit' => '1309.35']);
        $by = ['merchant' => $merchant->ulid, 'payment_method' => 'account'];
        $this->ready($t, $b, $by);
        $this->in($t, fn () => app(Invoicing::class)->issue($merchant, 'PKR', $owner));
        $this->ready($t, $b, $by);
        $third = $this->book($t, $b, $by);
        $this->refused('exceeds the credit limit', $t, fn () => $this->book($t, $b, $by));
        // Someone else pays: no credit needed.
        $this->book($t, $b, [...$by, 'payment_method' => 'sender_cash']);
        $this->move($t, $third, 'cancelled');
        $this->book($t, $b, $by);
        $this->refused('exceeds the credit limit', $t, fn () => $this->book($t, $b, $by));
        $this->pays($t, $merchant, '436.45', $b);
        $this->book($t, $b, $by);
        $this->assertBooksRight($t);
    }

    public function test_expenses_bills_and_their_reversal(): void
    {
        [$t, $b, $owner] = [$this->tenant, $this->branch, $this->owner($this->tenant)];
        $bank = $this->bank($t);
        [$fuel, $income, $supplier] = $this->in($t, fn () => [LedgerAccount::query()->where('code', '5100')->sole(), LedgerAccount::query()->where('purpose', 'other_income')->sole(), Supplier::create(['name' => 'City Fuel'])]);
        $spend = fn ($from, array $more = [], $account = null) => $this->in($t, fn () => app(Books::class)->spend($owner, $account ?? $fuel, $b, $supplier, $from, ['description' => 'Diesel', 'spent_on' => now('Asia/Karachi')->toDateString(), 'currency' => 'PKR', 'net' => '1000', 'tax' => '160', ...$more], $this->id()));
        $this->refused('till of this branch', $t, fn () => $spend($b));
        $this->refused('Choose an expense account', $t, fn () => $spend($bank, account: $income));
        $paid = $spend($bank);
        $this->assertHolds(['bank' => '-1160.00', 'tax_payable' => '-160.00'], $t);
        $bill = $spend(null);
        $this->assertHolds(['suppliers' => '1160.00'], $t);
        $this->in($t, fn () => app(Books::class)->payBill($owner, $bill, $bank, 'TRF-9', now('Asia/Karachi')->toDateString()));
        $this->assertHolds(['suppliers' => '0.00', 'bank' => '-2320.00'], $t);
        $this->refused('paid already', $t, fn () => app(Books::class)->payBill($owner, $bill, $bank, 'x', now('Asia/Karachi')->toDateString()));
        foreach ([$paid, $bill] as $e) {
            $this->in($t, fn () => app(Books::class)->undoExpense($owner, $e, 'Wrong company'));
        }
        $this->assertHolds(['bank' => '0.00', 'suppliers' => '0.00', 'tax_payable' => '0.00'], $t);
        $this->refused('reversed already', $t, fn () => app(Books::class)->undoExpense($owner, $bill, 'x'));
    }
}
