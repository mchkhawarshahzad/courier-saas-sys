<?php

namespace Database\Seeders;

use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Accounts;
use App\Modules\Finance\BillingRun;
use App\Modules\Finance\Books;
use App\Modules\Finance\CashDesk;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinanceSettings;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\Payout;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Payments;
use App\Modules\Finance\Payouts;
use App\Modules\Finance\Settlements;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Pricing\Models\PriceZone;
use App\Modules\Pricing\Models\Promotion;
use App\Modules\Pricing\Models\RateCard;
use App\Modules\Pricing\RateCards;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

/** The money of the demo companies: the cash of every evening, the weekly settlements and invoices, and the bills. */
class DemoFinance
{
    private User $owner;

    private User $finance;

    private BankAccount $bank;

    private string $currency;

    private int $factor;

    public function __construct(
        private readonly TenantContext $context, private readonly CashDesk $desk, private readonly Settlements $settlements, private readonly Payouts $payouts, private readonly Payments $payments,
        private readonly Books $books, private readonly BillingRun $billing, private readonly RateCards $cards, private readonly Ledger $ledger, private readonly Accounts $accounts,
    ) {}

    /** @param  list<Merchant>  $merchants */
    public function open(User $owner, array $merchants, int $factor): void
    {
        $tenant = $this->context->tenantOrFail();
        [$this->owner, $this->finance, $this->currency, $this->factor] = [$owner, User::query()->where('name', 'Lin Chen')->firstOrFail(), $tenant->currency, $factor];
        FinanceSettings::current()->update(['tax_number' => 'TAX-204418']);
        $this->bank = BankAccount::create(['name' => 'Main account', 'bank_name' => 'First Commercial Bank', 'account_number' => '0012048817302', 'currency' => $this->currency]);
        $this->books->enter($owner, [
            ['account' => $this->accounts->get('bank'), 'holder' => $this->bank, 'debit' => $this->money(6000)->amount(), 'credit' => '0'],
            ['account' => $this->accounts->get('opening'), 'holder' => null, 'debit' => '0', 'credit' => $this->money(6000)->amount()],
        ], $this->currency, 'Bank balance at the start', $this->ledger->today(), $this->id());
        Rider::query()->update(['pay_per_delivery' => $this->money(0.6)->amount(), 'pay_per_pickup' => $this->money(0.3)->amount()]);

        foreach ($merchants as $i => $merchant) {
            $merchant->update(['billing_cycle' => $i === 2 ? 'manual' : 'weekly', 'settlement_cycle' => $i === 2 ? 'manual' : 'weekly', 'credit_limit' => $merchant->billing_type === 'account' ? $this->money(900)->amount() : null]);
            MerchantBankAccount::create(['merchant_id' => $merchant->id, 'currency' => $this->currency, 'holder' => $merchant->business_name, 'bank_name' => 'City Bank', 'account_number' => '00700'.(4410 + $i).'8821', 'status' => $i === 3 ? 'pending' : 'checked', ...($i === 3 ? [] : ['checked_by' => $this->finance->id, 'checked_at' => now()])]);
        }

        // A contract of the largest merchant, an area, an offer and a second currency.
        $list = RateCard::query()->firstOrFail()->versions()->with('rules.slabs', 'surcharges')->whereNotNull('published_at')->latest('version')->firstOrFail();
        $contract = $this->cards->create("Contract {$merchants[0]->business_name}", $this->currency, $merchants[0], $list)->load('versions')->draft();
        $contract->rules()->with('slabs')->get()->flatMap->slabs->each(fn ($slab) => $slab->update(['amount' => bcmul($slab->amount, '0.9', 2)]));
        $this->cards->publish($contract, $owner, $this->ledger->today());
        PriceZone::create(['name' => 'Remote places'])->places()->create(['country' => $tenant->country, 'postal_prefix' => '99']);
        Promotion::create(['name' => 'Welcome offer', 'code' => 'WELCOME10', 'kind' => 'percent', 'value' => '10', 'starts_on' => now()->subDays(3)->toDateString(), 'ends_on' => now()->addDays(60)->toDateString(), 'usage_limit' => 500]);
        ExchangeRate::create(['base_currency' => $this->currency, 'currency' => $this->currency === 'EUR' ? 'USD' : 'EUR', 'rate' => match ($this->currency) {
            'PKR' => '305', 'PLN' => '4.3', 'EGP' => '52', default => '1'
        }, 'effective_on' => now()->subDay()->toDateString()]);
    }

    /** What happens with the money on a day. */
    public function day(int $ago, DemoNetwork $network): void
    {
        $week = (int) now($this->context->tenantOrFail()->timezone)->isoWeekday();
        $network->at(545, fn () => $this->bank());

        if ($ago % 7 === 1) {
            $network->at(560, fn () => $this->settle($ago));
        }

        if ($ago % 7 === 5) {
            $network->at(570, fn () => $this->bills($ago));
        }

        $network->at(550, function () use ($week) {
            if ($week === 1) {
                $this->billing->run();
            }
        });
        $network->at($ago ? 1010 : 755, fn () => $this->evening($ago));
    }

    /** Riders hand in and the branch counts. Every third day the till goes to the bank. */
    private function evening(int $ago): void
    {
        foreach (Rider::query()->with('user', 'branch')->orderBy('id')->get() as $i => $rider) {
            if (CashCollection::query()->where('rider_id', $rider->id)->where('state', 'rider')->doesntExist()) {
                continue;
            }

            $transfer = $this->desk->handOver($rider->user, $rider, $rider->branch, $this->currency, null, $this->id());

            // Today one handover still waits to be counted.
            if ($ago === 0) {
                break;
            }

            $short = $i === 0 && in_array($ago, [1, 12], true);
            $this->desk->count($this->owner, $transfer, $short ? $transfer->money('amount')->minus($this->money(1))->amount() : $transfer->amount, $short ? 'One note is missing.' : null);

            if ($short && $ago > 1) {
                $this->desk->decide($this->owner, $transfer->refresh()->difference()->firstOrFail(), 'deducted', 'Agreed with the rider.');
            }
        }

        if ($ago % 3 === 1) {
            foreach (Branch::query()->orderBy('id')->get() as $branch) {
                $till = $this->ledger->balance('branch_cash', $this->currency, $branch->id);

                if (! $till->isZero() && ! $till->isNegative()) {
                    $this->desk->send($this->owner, $branch, $this->bank, $till, 'DEP-'.Str::upper(Str::random(6)), null, $this->id());
                }
            }
        }
    }

    /** What is seen on the statement of the bank. Money sent yesterday is on its way when the demo opens. */
    private function bank(): void
    {
        foreach (CashTransfer::query()->where('kind', 'remittance')->where('status', 'sent')->where('sent_at', '<', now()->subHours(30))->get() as $transfer) {
            $this->desk->receive($this->finance, $transfer, $transfer->amount);
        }

        foreach (Payout::query()->where('status', 'ordered')->where('created_at', '<', now()->subHours(30))->get() as $payout) {
            $this->payouts->confirm($this->finance, $payout, 'TRF-'.Str::upper(Str::random(7)), $this->ledger->today());
        }
    }

    private function settle(int $ago): void
    {
        [, $count] = $this->settlements->prepareBatch($this->owner, 'weekly', $this->id());
        $waiting = Settlement::query()->with('merchant')->where('status', 'prepared')->latest('id')->limit($count)->get();

        foreach ($waiting as $i => $settlement) {
            // The last batch: one waits for approval, the others are approved and one of them is ordered.
            if ($ago === 1 && $i === 0) {
                continue;
            }

            $this->settlements->approve($this->finance, $settlement);
            $settlement->refresh();
            $to = MerchantBankAccount::query()->where('merchant_id', $settlement->merchant_id)->where('status', 'checked')->first();

            if ($settlement->money('net')->isZero() || ! $to || ($ago === 1 && $i > 1)) {
                continue;
            }

            $this->payouts->order($this->owner, $settlement, $settlement->money('net'), $this->bank, $to, $this->id());
        }

        // Whoever was invoiced and has not paid through a settlement transfers it. One merchant is late.
        $late = Invoice::query()->with('merchant')->open()->where('issued_on', '<', now()->subDays(6)->toDateString())->orderBy('id')->get()->all();

        foreach (array_slice($late, 1) as $invoice) {
            $this->payments->record($this->finance, $invoice->merchant, $invoice->open(), $this->bank, ['reference' => 'IN-'.Str::upper(Str::random(7))], $this->id());
        }
    }

    private function bills(int $ago): void
    {
        $supplier = Supplier::query()->firstOrCreate(['name' => 'Northway Motors'], ['contact' => 'billing@northway.example']);
        $spend = fn (string $code, float $amount, string $what, ?Supplier $from) => $this->books->spend($this->finance, LedgerAccount::query()->where('code', $code)->firstOrFail(), Branch::query()->orderBy('id')->firstOrFail(), $from, $from ? null : $this->bank,
            ['description' => $what, 'spent_on' => $this->ledger->today(), 'currency' => $this->currency, 'net' => $this->money($amount)->amount(), 'tax' => $this->money($amount * 0.15)->amount(), 'reference' => 'B-'.random_int(1000, 9999)], $this->id());
        $spend('5100', 14 + $ago % 5, 'Fuel for the week', null);

        if ($ago > 20) {
            $spend('5300', 60, 'Rent of the office', null);
        }

        if ($ago < 15) {
            $spend('5110', 22, 'Service of a van', $supplier);
        }

        foreach (Expense::query()->where('paid_from', 'unpaid')->where('spent_on', '<', now()->subDays(6)->toDateString())->get() as $bill) {
            $this->books->payBill($this->finance, $bill, $this->bank, 'BILL-'.$bill->number, $this->ledger->today());
        }
    }

    private function money(float $of): Money
    {
        return Money::of(number_format($of * $this->factor, 2, '.', ''), $this->currency);
    }

    private function id(): string
    {
        return (string) Str::uuid();
    }
}
