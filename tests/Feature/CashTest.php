<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\RunWork;
use App\Modules\Finance\CashDesk;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashDifference;
use App\Modules\Finance\Models\FinanceSettings;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Payouts;
use App\Modules\Finance\Settlements;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Returns\Returns;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Finance;
use Tests\TestCase;

/** Cash on delivery, from the door to the merchant's bank account. */
class CashTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Rider $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->branch = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->rider = $this->rider($this->tenant, $this->branch, details: ['pay_per_delivery' => '40']);
        // Freight 350, fuel 26.25, COD fee at least 50; tax 16 % = 68.20; together 494.45.
    }

    public function test_the_eleven_steps_from_booking_to_a_completed_settlement(): void
    {
        [$t, $b, $r] = [$this->tenant, $this->branch, $this->rider];
        $head = $this->branch($t, 'HQ');
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $bank = $this->bank($t);
        $accountant = $this->staff($t, 'accountant', 'Farah Accountant');
        $manager = $this->staff($t, 'finance_manager', 'Imran Manager');

        // 1. Booked: nothing is money yet, but the amount is expected.
        $shipment = $this->book($t, $b, ['destination_branch' => $b->ulid, 'merchant' => $merchant->ulid, 'payment_method' => 'account', 'cod_amount' => '3000']);
        $this->assertHolds(['cod_payable' => '0.00', 'uninvoiced' => '0.00'], $t, 'booked');
        $this->scanIn($t, $b, $shipment);
        $this->assertHolds(['uninvoiced' => '494.45', 'shipping_income' => '426.25', 'tax_payable' => '68.20'], $t, 'accepted');

        // 2, 3. The rider delivers and takes the money.
        $this->sendOut($t, $r, $shipment);
        $this->refused('3,000', $t, fn () => $this->handOver($t, $shipment, ['collected' => '2900']));
        $this->handOver($t, $shipment, ['collected' => '3000']);
        $this->assertHolds(['rider_cash' => '3000.00', 'cod_payable' => '3000.00', 'rider_pay' => '40.00', 'rider_commission' => '40.00'], $t, 'collected');

        // 4. The rider hands it in. 5. The branch counts it.
        $transfer = $this->handIn($t, $r, $b);
        $this->assertHolds(['rider_cash' => '0.00', 'awaiting_count' => '3000.00'], $t, 'handed in');
        $desk = fn ($do) => $this->in($t, fn () => $do(app(CashDesk::class)));
        $this->refused('Someone else must count', $t, fn () => app(CashDesk::class)->count($r->user, $transfer, '3000'));
        $desk(fn ($d) => $d->count($this->owner($t), $transfer, '3000'));
        $this->refused('counted already', $t, fn () => app(CashDesk::class)->count($this->owner($t), $transfer, '3000'));
        $this->assertHolds(['awaiting_count' => '0.00', 'branch_cash' => '3000.00'], $t, 'counted');

        // 6. To the head office, 7. which confirms it, and on to the bank.
        $sent = $desk(fn ($d) => $d->send($this->owner($t), $b, $head, $this->pkr('3000'), null, null, $this->id()));
        $this->assertHolds(['branch_cash' => '0.00', 'cash_in_transit' => '3000.00'], $t, 'sent');
        $this->refused('other than the sender', $t, fn () => app(CashDesk::class)->receive($this->owner($t), $sent, '3000'));
        $desk(fn ($d) => $d->receive($manager, $sent, '3000'));
        $this->assertSame('reconciled', $this->in($t, fn () => CashCollection::query()->sole()->state));
        $deposit = $desk(fn ($d) => $d->send($manager, $head, $bank, $this->pkr('3000'), 'SLIP-1', null, $this->id()));
        $desk(fn ($d) => $d->receive($this->owner($t), $deposit, '3000'));
        $this->assertHolds(['cash_in_transit' => '0.00', 'branch_cash' => '0.00', 'bank' => '3000.00'], $t, 'at the bank');

        // 8. Prepared, less the shipping charge. 9. Approved by someone else.
        $settlement = $this->in($t, fn () => app(Settlements::class)->prepare($accountant, $merchant, 'PKR', ['adjustments' => [['description' => 'Packing', 'amount' => '-5.55']]], $this->id()));
        $this->assertSame(['3000.0000', '500.0000', '2500.0000'], [$settlement->gross, $settlement->deductions, $settlement->net]);
        $this->refused('Someone other than the person who prepared it', $t, fn () => app(Settlements::class)->approve($accountant, $settlement));
        $this->refused('Only an approved settlement', $t, fn () => app(Payouts::class)->order($manager, $settlement, $this->pkr('1'), $bank, $this->merchantBank($t, $merchant), $this->id()));
        $this->in($t, fn () => app(Settlements::class)->approve($manager, $settlement));
        $this->assertHolds(['cod_payable' => '0.00', 'settlements_payable' => '2500.00', 'uninvoiced' => '0.00', 'receivables' => '0.00', 'merchant_credit' => '0.00', 'adjustments' => '-5.55'], $t, 'approved');
        $invoice = $this->in($t, fn () => Invoice::query()->sole());
        $this->assertSame(['494.4500', '494.4500'], [$invoice->total, $invoice->settled]);

        // 10. Paid out in two parts, to a checked bank account only.
        $this->refused('has been checked', $t, fn () => app(Payouts::class)->order($manager, $settlement, $this->pkr('1'), $bank, $this->merchantBank($t, $merchant, 'pending'), $this->id()));
        $to = $this->merchantBank($t, $merchant);
        $pay = fn ($do) => $this->in($t, fn () => $do(app(Payouts::class)));
        $first = $pay(fn ($p) => $p->order($manager, $settlement, $this->pkr('1000'), $bank, $to, $this->id()));
        $this->refused('Only', $t, fn () => app(Payouts::class)->order($manager, $settlement, $this->pkr('1500.01'), $bank, $to, $this->id()));
        $this->assertHolds(['bank' => '3000.00'], $t, 'only ordered');
        $pay(fn ($p) => $p->confirm($manager, $first, 'TRF-1', now('Asia/Karachi')->toDateString()));
        $this->assertSame('part_paid', $settlement->refresh()->status);
        $second = $pay(fn ($p) => $p->order($manager, $settlement, $this->pkr('1500'), $bank, $to, $this->id()));
        $this->refused('recorded already', $t, fn () => app(Payouts::class)->confirm($manager, $second, 'TRF-1', now('Asia/Karachi')->toDateString()));
        $pay(fn ($p) => $p->confirm($manager, $second, 'TRF-2', now('Asia/Karachi')->toDateString()));

        // 11. Completed.
        $this->assertSame('completed', $settlement->refresh()->status);
        $this->assertHolds(['settlements_payable' => '0.00', 'bank' => '500.00'], $t, 'completed');
        $this->refused('no collected cash', $t, fn () => app(Settlements::class)->prepare($accountant, $merchant, 'PKR', [], $this->id()));

        // The bank sends the second part back: it is owed again and can be paid again.
        $pay(fn ($p) => $p->fail($manager, $second, 'Account closed'));
        $this->assertSame(['part_paid', '1000.0000'], [$settlement->refresh()->status, $settlement->paid]);
        $this->assertHolds(['settlements_payable' => '1500.00', 'bank' => '2000.00'], $t, 'sent back');
        $third = $pay(fn ($p) => $p->order($manager, $settlement, $this->pkr('1500'), $bank, $to, $this->id()));
        $pay(fn ($p) => $p->confirm($manager, $third, 'TRF-2', now('Asia/Karachi')->toDateString()));
        $this->assertHolds(['settlements_payable' => '0.00', 'bank' => '500.00'], $t, 'paid again');
    }

    public function test_each_currency_is_collected_settled_and_paid_by_itself(): void
    {
        [$t, $b, $r] = [$this->tenant, $this->branch, $this->rider];
        $this->in($t, fn () => ExchangeRate::create(['base_currency' => 'PKR', 'currency' => 'USD', 'rate' => '280', 'effective_on' => '2020-01-01']));
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $ship = fn (string $currency, string $cod) => $this->delivered($t, $b, $r, ['merchant' => $merchant->ulid, 'payment_method' => 'account', 'currency' => $currency, 'cod_amount' => $cod]);
        $ship('USD', '50');
        $ship('PKR', '3000');

        $this->in($t, function () use ($t, $b, $r, $merchant) {
            [$desk, $owner, $manager] = [app(CashDesk::class), $this->owner($t), $this->staff($t, 'finance_manager', 'Second Person')];
            $bank = BankAccount::create(['name' => 'Dollars', 'bank_name' => 'HBL', 'account_number' => 'PK2', 'currency' => 'USD']);
            $balance = fn (string $of, string $currency) => app(Ledger::class)->balance($of, $currency)->format();
            $dollars = $desk->handOver($r->user, $r, $b, 'USD', null, $this->id());
            $this->assertSame(['USD', '50.0000'], [$dollars->currency, $dollars->amount]);
            $desk->count($owner, $dollars, '50');
            $desk->count($owner, $rupees = $desk->handOver($r->user, $r, $b, 'PKR', null, $this->id()), $rupees->amount);
            $sent = $desk->send($owner, $b, $bank, Money::of('50', 'USD'), 'SLIP', null, $this->id());
            $desk->receive($manager, $sent, '50');

            [, $count] = app(Settlements::class)->prepareBatch($owner, null, $this->id());
            $this->assertSame(2, $count);
            $settlement = Settlement::query()->where('currency', 'USD')->sole();
            app(Settlements::class)->approve($manager, $settlement);
            $net = $settlement->refresh()->money('net');
            $this->assertSame('50.0000', $settlement->gross);
            $account = fn (string $currency) => MerchantBankAccount::create(['merchant_id' => $merchant->id, 'currency' => $currency, 'holder' => 'Shop', 'bank_name' => 'Meezan', 'account_number' => "PK{$currency}", 'status' => 'checked']);

            try {
                app(Payouts::class)->order($owner, $settlement, $net, $bank, $account('PKR'), $this->id());
                $this->fail('Dollars went to an account in rupees.');
            } catch (DomainRuleViolation $e) {
                $this->assertStringContainsString('USD', $e->getMessage());
            }

            $payout = app(Payouts::class)->order($owner, $settlement, $net, $bank, $account('USD'), $this->id());
            app(Payouts::class)->confirm($manager, $payout, 'TRF-1', app(Ledger::class)->today());
            $this->assertSame('completed', $settlement->refresh()->status);
            $this->assertSame([$settlement->money('deductions')->format(), 'USD 0.00', 'USD 0.00', 'USD 0.00'], [$balance('bank', 'USD'), $balance('cod_payable', 'USD'), $balance('settlements_payable', 'USD'), $balance('receivables', 'USD')]);
            $this->assertSame('PKR 3,000.00', $balance('cod_payable', 'PKR'));
        });
        $this->assertBooksRight($t);
    }

    public function test_a_difference_stays_open_until_someone_decides(): void
    {
        [$t, $b, $r] = [$this->tenant, $this->branch, $this->rider];
        $count = function (string $cod, string $counted) use ($t, $b, $r) {
            $this->delivered($t, $b, $r, ['cod_amount' => $cod]);
            $transfer = $this->handIn($t, $r, $b);
            $this->refused('Count again', $t, fn () => app(CashDesk::class)->count($this->owner($t), $transfer, $counted));
            $this->in($t, fn () => app(CashDesk::class)->count($this->owner($t), $transfer, $counted, 'Counted twice'));

            return $this->in($t, fn () => CashDifference::query()->latest('id')->firstOrFail());
        };
        $decide = fn (CashDifference $d, string $what, ?string $note = 'A reason') => $this->in($t, fn () => app(CashDesk::class)->decide($this->owner($t), $d, $what, $note));
        $till = $this->holds($t, 'branch_cash'); // the senders' own charges are in it too

        $short = $count('1000', '900');
        $this->assertHolds(['rider_differences' => '100.00', 'rider_cash' => '0.00'], $t);
        $this->refused('decided already', $t, fn () => app(CashDesk::class)->decide($this->owner($t), $short, 'returned', null));
        $decide($short, 'deducted');
        $this->assertHolds(['rider_differences' => '0.00', 'rider_pay' => '-60.00'], $t);
        $this->refused('decided already', $t, fn () => app(CashDesk::class)->decide($this->owner($t), $short, 'paid', null));
        $decide($count('1000', '950'), 'written_off');
        $this->assertHolds(['cash_differences' => '50.00', 'rider_pay' => '-20.00'], $t);
        $decide($count('1000', '980'), 'paid');
        $over = $count('1000', '1010');
        $this->assertHolds(['rider_differences' => '-10.00'], $t);
        $decide($over, 'returned');
        $this->assertHolds(['rider_differences' => '0.00', 'cod_payable' => '4000.00', 'branch_cash' => bcadd($till, bcadd('3850', bcmul('494.45', '4', 2), 2), 2)], $t);
        $this->assertSame(4, $this->in($t, fn () => CashDifference::query()->where('status', '!=', 'open')->count()));
    }

    public function test_who_pays_the_charges_and_when(): void
    {
        [$t, $b, $r] = [$this->tenant, $this->branch, $this->rider];
        // The sender at the counter, without an account.
        $walkIn = $this->ready($t, $b, ['cod_amount' => '800']);
        $this->assertHolds(['branch_cash' => '494.45', 'shipping_income' => '426.25', 'uninvoiced' => '0.00'], $t, 'sender at the counter');
        // Paid to the rider who fetches the parcel.
        $fetched = $this->book($t, $b);
        $this->assignTo($t, $r, $fetched);
        $stop = $this->stopOf($t, $fetched);
        $this->in($t, function () use ($r, $stop, $fetched) {
            app(Dispatcher::class)->start($r->user, $stop->run);
            app(RunWork::class)->collect($r->user, $stop->fresh(), $fetched->pieces()->value('barcode'));
        });
        $this->assertHolds(['rider_cash' => '436.45', 'branch_cash' => '494.45'], $t, 'sender paid the rider');
        $this->scanIn($t, $b, $fetched);
        $this->assertHolds(['rider_cash' => '436.45', 'branch_cash' => '494.45', 'shipping_income' => '802.50'], $t, 'once only');
        $first = $this->handIn($t, $r, $b);
        $this->in($t, fn () => app(CashDesk::class)->count($this->owner($t), $first, '436.45'));
        // Stopped before it left: the sender gets the money back.
        $this->move($t, $fetched, 'on_hold');
        $this->move($t, $fetched, 'cancelled');
        $this->assertHolds(['branch_cash' => '494.45', 'shipping_income' => '426.25'], $t, 'cancelled');

        // The receiver pays both.
        $receiver = $this->ready($t, $b, ['payment_method' => 'receiver_pays', 'cod_amount' => '1000']);
        $this->assertHolds(['shipping_income' => '426.25'], $t, 'nothing before the delivery');
        $this->sendOut($t, $r, $receiver);
        $this->handOver($t, $receiver, ['collected' => '1494.45']);
        $this->assertHolds(['rider_cash' => '1494.45', 'cod_payable' => '1000.00', 'shipping_income' => '852.50'], $t, 'receiver paid');

        // A mistake is corrected while the rider still has the money.
        $this->in($t, fn () => app(StatusMachine::class)->correct($receiver->refresh(), $this->owner($t), 'Wrong parcel', $this->id()));
        $this->assertHolds(['rider_cash' => '0.00', 'cod_payable' => '0.00', 'shipping_income' => '426.25', 'rider_pay' => '0.00'], $t, 'corrected');

        // The walk-in sender's cash is paid out from the till, once.
        $this->sendOut($t, $r, $walkIn);
        $this->handOver($t, $walkIn, ['collected' => '800']);
        $cash = $this->in($t, fn () => CashCollection::query()->where('shipment_id', $walkIn->id)->where('kind', 'delivery')->sole());
        $this->refused('not counted yet', $t, fn () => app(Payouts::class)->sender($this->owner($t), $cash, $b, 'Sana Sender', null, $this->id()));
        $transfer = $this->handIn($t, $r, $b);
        $this->refused('been handed over', $t, fn () => app(CashDesk::class)->handOver($r->user, $r, $b, 'PKR', null, $this->id()));
        $this->in($t, fn () => app(CashDesk::class)->count($this->owner($t), $transfer, '800'));
        $id = $this->id();
        $payout = fn () => $this->in($t, fn () => app(Payouts::class)->sender($this->owner($t), $cash, $b, 'Sana Sender', null, $id));
        $this->assertSame($payout()->id, $payout()->id);
        $this->refused('paid out already', $t, fn () => app(Payouts::class)->sender($this->owner($t), $cash, $b, 'Sana Sender', null, $this->id()));
        $this->assertHolds(['branch_cash' => '494.45', 'cod_payable' => '0.00'], $t, 'paid to the sender');
        $this->refused('has moved on', $t, fn () => app(StatusMachine::class)->correct($walkIn->refresh(), $this->owner($t), 'x', $this->id()));

        // Rider pay.
        $this->in($t, fn () => app(Payouts::class)->rider($this->owner($t), $r, $b, null, $this->id()));
        $this->assertHolds(['branch_cash' => '454.45', 'rider_pay' => '0.00', 'rider_commission' => '40.00'], $t, 'rider paid');
        $this->refused('nothing to pay', $t, fn () => app(Payouts::class)->rider($this->owner($t), $r, $b, null, $this->id()));
    }

    public function test_settlements_use_what_is_ready_and_can_be_discarded(): void
    {
        [$t, $b, $r] = [$this->tenant, $this->branch, $this->rider];
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $by = ['merchant' => $merchant->ulid, 'payment_method' => 'account'];
        $accountant = $this->staff($t, 'accountant', 'Farah Accountant');
        $this->cashOf($t, $b, $r, [...$by, 'cod_amount' => '600']);
        $this->delivered($t, $b, $r, [...$by, 'cod_amount' => '700']);
        $prepare = fn (array $o = []) => $this->in($t, fn () => app(Settlements::class)->prepare($accountant, $merchant, 'PKR', $o, $this->id()));

        $this->in($t, fn () => FinanceSettings::current()->update(['settle_after' => 'reconciled']));
        $this->refused('no collected cash', $t, fn () => $prepare());
        $this->in($t, fn () => FinanceSettings::current()->update(['settle_after' => 'counted']));
        // Only the counted 600, and only the charge it covers.
        $this->refused('higher than', $t, fn () => $prepare(['adjustments' => [['description' => 'x', 'amount' => '-9000']]]));
        $s = $prepare();
        $this->assertSame(['600.0000', '494.4500', '105.5500'], [$s->gross, $s->deductions, $s->net]);
        $this->refused('no collected cash', $t, fn () => $prepare());

        $owner = $this->owner($t);
        $this->in($t, fn () => app(Settlements::class)->approve($owner, $s));
        $this->assertHolds(['settlements_payable' => '105.55', 'uninvoiced' => '494.45', 'cod_payable' => '700.00'], $t);
        $this->refused('Only someone who approves', $t, fn () => app(Settlements::class)->discard($accountant, $s, 'x'));
        $this->in($t, fn () => app(Settlements::class)->discard($owner, $s, 'Wrong merchant'));
        // The invoice stays and is open again.
        $this->assertHolds(['settlements_payable' => '0.00', 'receivables' => '494.45', 'cod_payable' => '1300.00', 'merchant_credit' => '0.00'], $t);
        $again = $prepare(['charges' => false]);
        $this->assertSame(['invoice', 'collection'], $this->in($t, fn () => $again->items()->reorder('kind', 'desc')->pluck('kind')->all()));
        $this->in($t, fn () => app(Settlements::class)->approve($owner, $again));
        $this->assertHolds(['receivables' => '0.00', 'settlements_payable' => '105.55'], $t);

        // One batch for all merchants, once per request.
        $transfer = $this->handIn($t, $r, $b);
        $this->in($t, fn () => app(CashDesk::class)->count($owner, $transfer, '700'));
        $id = $this->id();
        [$batch, $made] = $this->in($t, fn () => app(Settlements::class)->prepareBatch($accountant, null, $id));
        $this->assertSame([$batch, 1], [$this->in($t, fn () => app(Settlements::class)->prepareBatch($accountant, null, $id))[0], $made]);
        $this->assertSame(1, $this->in($t, fn () => Settlement::query()->where('batch', $batch)->count()));
        $this->assertBooksRight($t);
    }

    public function test_returns_charge_the_merchant_or_the_sender_who_collects(): void
    {
        [$t, $b, $r] = [$this->tenant, $this->branch, $this->rider];
        $merchant = $this->merchant($t);
        $back = function (Shipment $s, string $charge) use ($t) {
            $return = $this->in($t, fn () => app(Returns::class)->ask($this->owner($t), $s->refresh(), ['kind' => 'origin', 'reason' => 'refused', 'charge' => $charge])->refresh());
            $due = $this->in($t, fn () => app(ShipmentMoney::class)->due($s->refresh(), true)['total']->amount());
            $this->in($t, fn () => app(Returns::class)->handOver($this->owner($t), $return, ['operation_id' => $this->id(), 'recipient' => 'Sana', 'collected' => $due]));
        };
        // The receiver was to pay but refused: the merchant owes the way there and the way back.
        $m = $this->ready($t, $b, ['merchant' => $merchant->ulid, 'payment_method' => 'receiver_pays', 'cod_amount' => '1000']);
        $back($m, '100');
        $this->assertHolds(['uninvoiced' => '610.45', 'return_income' => '100.00', 'cod_payable' => '0.00'], $t, 'merchant');
        // A sender without an account pays the same at the counter.
        $w = $this->ready($t, $b, ['payment_method' => 'receiver_pays', 'cod_amount' => '1000']);
        $back($w, '100');
        $this->assertHolds(['branch_cash' => '610.45', 'return_income' => '200.00'], $t, 'walk-in');
        // Taken back by mistake.
        $this->in($t, fn () => app(StatusMachine::class)->correct($m->refresh(), $this->owner($t), 'x', $this->id()));
        $this->assertHolds(['uninvoiced' => '0.00', 'return_income' => '100.00'], $t, 'corrected');
    }
}
