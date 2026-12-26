<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashDifference;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinanceSettings;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Payout;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Finance;
use Tests\TestCase;

/** The same money, moved through the pages by the people who do it. */
class FinanceScreensTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Rider $rider;

    private Merchant $merchant;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->rider = $this->rider($this->tenant, $this->branch, details: ['pay_per_delivery' => '40']);
        $this->merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        $this->url = $this->url($this->tenant, '');
    }

    /** Every request as a fresh PHP process would handle it. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function enter(User $user): static
    {
        return $this->signIn($this->tenant, $user);
    }

    private function newest(string $model)
    {
        return $this->in($this->tenant, fn () => $model::query()->latest('id')->firstOrFail());
    }

    public function test_cash_travels_from_the_rider_to_the_bank_of_the_merchant_through_the_pages(): void
    {
        $t = $this->tenant;
        $s = $this->delivered($t, $this->branch, $this->rider, ['merchant' => $this->merchant->ulid, 'payment_method' => 'account', 'cod_amount' => '3000']);
        $cashier = $this->staff($t, 'cashier', 'Cashier');
        $this->assign($t, $cashier, [$this->branch->ulid => 'branch']);
        $accountant = $this->staff($t, 'accountant', 'Accountant');
        $manager = $this->staff($t, 'finance_manager', 'Manager');
        $nadia = $this->portalUser($t, $this->merchant);
        $bank = $this->bank($t);

        // The rider hands in.
        $this->enter($this->rider->user)->get("{$this->url}/rider/cash")->assertOk()->assertSee('3,000.00')->assertSee($s->tracking_no);
        $collection = $this->newest(CashCollection::class);
        $this->post("{$this->url}/rider/cash", ['currency' => 'PKR', 'collections' => [$collection->ulid], 'operation_id' => $this->id()])->assertSessionHasNoErrors()->assertRedirect();
        $transfer = $this->newest(CashTransfer::class);

        // The cashier counts 100 too little; a manager takes it from the pay.
        $this->enter($cashier)->get("{$this->url}/app/cash?branch={$this->branch->ulid}")->assertOk()->assertSee($transfer->number);
        $this->get("{$this->url}/app/cash/transfers/{$transfer->ulid}")->assertOk()->assertSee('Count the cash')->assertDontSee('Expected');
        $this->post("{$this->url}/app/cash/transfers/{$transfer->ulid}/count", ['counted' => '2900'])->assertSessionHas('error');
        $this->post("{$this->url}/app/cash/transfers/{$transfer->ulid}/count", ['counted' => '2900', 'note' => 'One note is missing'])->assertSessionHas('status');
        $difference = $this->newest(CashDifference::class);
        $this->post("{$this->url}/app/cash/differences/{$difference->ulid}", ['decision' => 'written_off', 'note' => 'x'])->assertForbidden();
        $this->enter($manager)->get("{$this->url}/app/cash/transfers/{$transfer->ulid}")->assertOk()->assertSee('What happens with it?');
        $this->post("{$this->url}/app/cash/differences/{$difference->ulid}", ['decision' => 'written_off', 'note' => 'Lost'])->assertSessionHas('status');

        // From the till to the bank; the bank side is confirmed by someone who keeps the books.
        $this->enter($cashier)->post("{$this->url}/app/cash/send", ['from' => $this->branch->ulid, 'to' => "bank:{$bank->ulid}", 'currency' => 'PKR', 'amount' => '2900', 'reference' => 'SLIP-1', 'operation_id' => $this->id()])->assertSessionHasNoErrors();
        $deposit = $this->newest(CashTransfer::class);
        $this->post("{$this->url}/app/cash/transfers/{$deposit->ulid}/count", ['counted' => '2900'])->assertForbidden();
        $this->enter($this->owner($t))->post("{$this->url}/app/cash/transfers/{$deposit->ulid}/count", ['counted' => '2900'])->assertSessionHas('status');
        $this->assertSame('2900.00', $this->holds($t, 'bank', $bank->id));

        // The merchant enters bank details, staff check them.
        $this->enter($nadia)->post("{$this->url}/merchant/bank", $details = ['holder' => 'Nadia Stores', 'bank_name' => 'Meezan', 'account_number' => 'PK70MEZN0000001234567890', 'currency' => 'PKR', 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post("{$this->url}/merchant/bank", [...$details, 'password' => self::PASSWORD])->assertSessionHasNoErrors();
        $account = $this->newest(MerchantBankAccount::class);
        $this->get("{$this->url}/merchant/bank")->assertOk()->assertSee('7890')->assertDontSee('PK70MEZN0000001234567890');
        $this->enter($manager)->get("{$this->url}/app/settlements/banks")->assertOk();
        $this->post("{$this->url}/app/settlements/banks/{$account->ulid}", ['status' => 'checked'])->assertSessionHas('status');

        // Prepared by one, approved by another, paid by bank transfer.
        $this->enter($accountant)->get("{$this->url}/app/settlements")->assertOk()->assertSee($this->merchant->business_name);
        $this->get("{$this->url}/app/settlements/new/{$this->merchant->ulid}?currency=PKR")->assertOk()->assertSee($s->tracking_no);
        $this->post("{$this->url}/app/settlements/new/{$this->merchant->ulid}", ['currency' => 'PKR', 'collections' => [$collection->ulid], 'charges' => 1, 'adjustments' => [['description' => 'Packing', 'amount' => '-5.55']], 'operation_id' => $this->id()])->assertSessionHasNoErrors()->assertSessionHas('status');
        $settlement = $this->newest(Settlement::class);
        $page = "{$this->url}/app/settlements/{$settlement->ulid}";
        $this->assertSame('2500.0000', $settlement->net);
        $this->enter($nadia)->get("{$this->url}/merchant/settlements/{$settlement->ulid}")->assertNotFound();
        $this->enter($accountant)->post("{$page}/approve")->assertForbidden();
        $this->enter($manager)->get($page)->assertOk()->assertSee('Packing');
        $this->post("{$page}/approve")->assertSessionHas('status');
        $this->get($page)->assertOk()->assertSee('Pay out');
        $this->post("{$page}/pay", ['amount' => '2500', 'from' => "bank:{$bank->ulid}", 'operation_id' => $this->id()])->assertSessionHasErrors('account');
        $this->post("{$page}/pay", ['amount' => '2500', 'from' => "bank:{$bank->ulid}", 'account' => $account->ulid, 'operation_id' => $this->id()])->assertSessionHasNoErrors();
        $payout = $this->newest(Payout::class);
        $this->get("{$this->url}/app/payouts")->assertOk()->assertSee($payout->number);
        $csv = $this->post("{$this->url}/app/payouts/export", ['bank' => $bank->ulid])->assertOk()->streamedContent();
        $this->assertStringContainsString('PK70MEZN0000001234567890', $csv);
        $this->assertStringContainsString('2500.00', $csv);
        $this->post("{$this->url}/app/payouts/{$payout->ulid}/confirm", ['reference' => 'TRX-77', 'paid_on' => now('Asia/Karachi')->toDateString()])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('completed', $settlement->refresh()->status);

        // The merchant sees all of it.
        $this->enter($nadia);
        $this->get("{$this->url}/merchant/settlements")->assertOk()->assertSee($settlement->number);
        $this->get("{$this->url}/merchant/settlements/{$settlement->ulid}")->assertOk()->assertSee('TRX-77')->assertSee('Packing');
        $this->get("{$this->url}/merchant/money")->assertOk()->assertSee($s->tracking_no)->assertSee('Balance at the end');
        $invoice = $this->newest(Invoice::class);
        $this->get("{$this->url}/merchant/invoices")->assertOk()->assertSee($invoice->number);
        $this->get("{$this->url}/merchant/invoices/{$invoice->ulid}")->assertOk()->assertSee('494.45');
        $this->assertStringStartsWith('%PDF', $this->get("{$this->url}/merchant/invoices/{$invoice->ulid}/pdf")->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->get("{$this->url}/merchant/settlements/{$settlement->ulid}/pdf")->assertOk()->getContent());
        $this->get("{$this->url}/merchant/invoices/receipts/{$this->newest(Payment::class)->ulid}")->assertOk();
        $this->get("{$this->url}/merchant/prices")->assertOk()->assertSee('350.00');
        $this->enter($this->owner($t))->get("{$this->url}/app/shipments/{$s->ulid}")->assertOk()->assertSee('Charged to the merchant')->assertSee($settlement->number);
        $this->assertBooksRight($t);
    }

    public function test_invoices_payments_and_books_through_the_pages(): void
    {
        $t = $this->tenant;
        $owner = $this->owner($t);
        $bank = $this->bank($t);
        $dollars = $this->bank($t, 'Second account');
        $today = now('Asia/Karachi')->toDateString();
        $this->scanIn($t, $this->branch, $s = $this->book($t, $this->branch, ['merchant' => $this->merchant->ulid, 'payment_method' => 'account']));
        $account = "{$this->url}/app/merchants/{$this->merchant->ulid}/account";

        $this->enter($owner)->get($account)->assertOk()->assertSee('Invoice the charges now');
        $this->get("{$this->url}/app/invoices")->assertOk()->assertSee('Not invoiced yet')->assertSee($this->merchant->business_name);
        $this->post("{$account}/invoice", ['currency' => 'PKR', 'operation_id' => $this->id()])->assertRedirect();
        $invoice = $this->newest(Invoice::class);
        $this->get("{$this->url}/app/invoices/{$invoice->ulid}")->assertOk()->assertSee($s->tracking_no);
        $this->post("{$this->url}/app/invoices/{$invoice->ulid}/notes", ['kind' => 'credit_note', 'amount' => '50', 'reason' => 'Late', 'operation_id' => $this->id()])->assertSessionHasNoErrors();
        $this->get("{$this->url}/app/invoices/{$this->newest(Invoice::class)->ulid}")->assertOk()->assertSee('Credit note');
        $this->assertStringStartsWith('%PDF', $this->get("{$this->url}/app/invoices/{$invoice->ulid}/pdf")->assertOk()->getContent());
        $pay = ['into' => "bank:{$bank->ulid}", 'currency' => 'PKR', 'amount' => (string) bcsub(bcsub($invoice->total, '50', 4), '-100', 4), 'reference' => 'IN-1', 'received_on' => $today, 'operation_id' => $this->id()];
        $this->post("{$account}/payments", $pay)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->post("{$account}/payments", $pay)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->in($t, fn () => Payment::query()->count()));
        $this->assertSame('100.00', $this->holds($t, 'merchant_credit'));
        $this->post("{$account}/refund", ['from' => "bank:{$bank->ulid}", 'currency' => 'PKR', 'amount' => '100', 'reference' => 'OUT-1', 'operation_id' => $this->id()])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->put("{$account}/terms", ['currency' => 'PKR', 'credit_limit' => '5000', 'billing_cycle' => 'weekly', 'payment_days' => '7', 'settlement_cycle' => 'weekly'])->assertSessionHasNoErrors();
        $this->assertSame('5000.0000', $this->merchant->refresh()->credit_limit);
        $this->get("{$this->url}/app/merchants/{$this->merchant->ulid}")->assertOk()->assertSee('Money account');

        // Expenses, bills, transfers and an entry by hand.
        $books = "{$this->url}/app/accounts";
        $fuel = $this->in($t, fn () => LedgerAccount::query()->where('type', 'expense')->whereNull('purpose')->orderBy('code')->firstOrFail());
        $expense = ['account' => $fuel->ulid, 'description' => 'Fuel', 'net' => '100', 'tax' => '16', 'currency' => 'PKR', 'spent_on' => $today];
        $this->post("{$books}/expenses", [...$expense, 'from' => "bank:{$bank->ulid}", 'reference' => 'E-1', 'operation_id' => $this->id()])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->post("{$books}/expenses", [...$expense, 'operation_id' => $this->id()])->assertSessionHas('error');
        $this->post("{$books}/expenses", [...$expense, 'supplier' => 'PSO', 'operation_id' => $this->id()])->assertSessionHas('status');
        $bill = $this->newest(Expense::class);
        $this->post("{$books}/expenses/{$bill->ulid}/pay", ['from' => "bank:{$bank->ulid}", 'reference' => 'E-2', 'paid_on' => $today])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->post("{$books}/expenses/{$bill->ulid}/reverse", ['reason' => 'Twice'])->assertSessionHas('status');
        $this->post("{$books}/transfer", ['from' => $bank->ulid, 'to' => $dollars->ulid, 'out' => '10', 'date' => $today, 'description' => 'Move', 'operation_id' => $this->id()])->assertSessionHasNoErrors();
        $rent = $this->in($t, fn () => LedgerAccount::query()->where('type', 'expense')->whereNull('purpose')->orderByDesc('code')->firstOrFail());
        $line = fn ($a, $d, $c) => ['account' => $a->ulid, 'debit' => $d, 'credit' => $c];
        $this->get("{$books}/new")->assertOk();
        $this->post("{$books}/journal", $entry = ['date' => $today, 'description' => 'Reclass', 'currency' => 'PKR', 'lines' => [$line($rent, '20', ''), $line($fuel, '', '19')], 'operation_id' => $this->id()])->assertSessionHas('error');
        $entry['lines'][1]['credit'] = '20';
        $this->post("{$books}/journal", $entry)->assertSessionHasNoErrors()->assertRedirect();
        $made = $this->newest(JournalEntry::class);
        $this->get("{$books}/journal/{$made->ulid}")->assertOk()->assertSee('Reclass');
        $this->post("{$books}/journal/{$made->ulid}/reverse", ['reason' => 'Wrong'])->assertRedirect();

        foreach (['', '/journal', "/journal?account={$fuel->ulid}&q=Fuel", '/expenses', '/expenses?view=unpaid', '/banks', '/check'] as $path) {
            $this->get($books.$path)->assertOk();
        }
        $this->get("{$books}/check")->assertSee('The books are right');
        $this->post($books, ['code' => '5999', 'name' => 'Gifts', 'type' => 'expense'])->assertSessionHasNoErrors();
        $gifts = $this->newest(LedgerAccount::class);
        $this->put("{$books}/account/{$gifts->ulid}", ['code' => '5998', 'name' => 'Presents'])->assertSessionHasNoErrors();
        $this->assertFalse($gifts->refresh()->is_active);
        $this->post("{$books}/banks", ['name' => 'Third', 'bank_name' => 'UBL', 'account_number' => '12345', 'currency' => 'PKR'])->assertSessionHasNoErrors();
        $this->put("{$books}/banks/{$this->newest(BankAccount::class)->ulid}", ['name' => 'Third', 'bank_name' => 'UBL', 'account_number' => '12346'])->assertSessionHasNoErrors();
        $this->put("{$books}/settings", ['settle_after' => 'reconciled', 'payment_days' => '30', 'invoice_note' => 'Thank you', 'tax_number' => 'NTN 1'])->assertSessionHasNoErrors();
        $this->post("{$books}/close", ['closed_through' => now('Asia/Karachi')->subDay()->toDateString()])->assertSessionHas('status');
        $this->assertNotNull($this->in($t, fn () => FinanceSettings::current()->closed_through));
        $this->post("{$account}/payments/{$this->newest(Payment::class)->ulid}/reverse", ['reason' => 'Bounced'])->assertSessionHas('error');
        $this->assertBooksRight($t);
    }

    public function test_pages_ask_for_their_permission_and_stay_within_the_branch(): void
    {
        $t = $this->tenant;
        $kid = $this->portalUser($t, $this->merchant, 'merchant_employee', 'Shipper');
        $this->cashOf($t, $this->branch, $this->rider, ['cod_amount' => '1000']);
        $transfer = $this->newest(CashTransfer::class);
        $far = $this->branch($t, 'KHI', 'Karachi');
        $cashier = $this->staff($t, 'cashier', 'Far Cashier');
        $this->assign($t, $cashier, [$far->ulid => 'branch']);
        $dispatcher = $this->staff($t, 'dispatch_officer', 'Dispatcher');

        foreach (['cash', 'settlements', 'payouts', 'invoices', 'accounts', 'accounts/journal', 'accounts/check', "merchants/{$this->merchant->ulid}/account"] as $path) {
            $this->enter($dispatcher)->get("{$this->url}/app/{$path}")->assertForbidden();
        }
        $this->enter($cashier)->get("{$this->url}/app/cash")->assertOk()->assertDontSee($this->rider->user->name);
        $this->get("{$this->url}/app/cash/transfers")->assertOk()->assertDontSee($transfer->number);
        $this->get("{$this->url}/app/cash/transfers/{$transfer->ulid}")->assertNotFound();
        $this->post("{$this->url}/app/cash/take", ['rider' => $this->rider->ulid, 'branch' => $far->ulid, 'currency' => 'PKR', 'operation_id' => $this->id()])->assertNotFound();
        $this->get("{$this->url}/app/accounts")->assertForbidden();
        foreach (['money', 'settlements', 'invoices', 'prices', 'bank'] as $path) {
            $this->enter($kid)->get("{$this->url}/merchant/{$path}")->assertForbidden();
        }
        $this->enter($this->rider->user)->get("{$this->url}/rider/cash")->assertOk();
    }
}
