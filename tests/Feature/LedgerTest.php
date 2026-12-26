<?php

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Finance\Accounts;
use App\Modules\Finance\Books;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\LedgerAudit;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Posting;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Network;
use Tests\TestCase;

class LedgerTest extends TestCase
{
    use Network, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
    }

    /** 10,000 postings and reversals in three currencies, against a model kept in plain arrays of whole cents. In four companies, to keep it quick. */
    #[TestWith([20261227])]
    #[TestWith([5])]
    #[TestWith([77])]
    #[TestWith([4096])]
    public function test_random_postings_balance_to_the_cent(int $seed): void
    {
        $tenant = $this->tenant();
        $branch = $this->branch($tenant, 'LHE');
        mt_srand($seed);

        $this->in($tenant, function () use ($tenant, $branch) {
            ExchangeRate::create(['base_currency' => 'PKR', 'currency' => 'USD', 'rate' => '281.35', 'effective_on' => today()->subDay()]);
            ExchangeRate::create(['base_currency' => 'PKR', 'currency' => 'EUR', 'rate' => '304.0721', 'effective_on' => today()->subDay()]);
            $ledger = app(Ledger::class);
            $accounts = ['branch_cash' => ['branch', $branch->id], 'bank' => ['bank', 7], 'rider_cash' => ['rider', 3], 'cod_payable' => ['merchant', 5], 'merchant_credit' => ['merchant', 5], 'receivables' => ['merchant', 5], 'shipping_income' => null, 'tax_payable' => null, 'adjustments' => null];
            $sign = fn (string $a) => in_array($a, ['branch_cash', 'bank', 'rider_cash', 'receivables', 'adjustments'], true) ? 1 : -1;
            $covered = ['branch_cash', 'rider_cash', 'cod_payable', 'merchant_credit'];
            $model = [];
            $entries = [];
            $posted = 0;
            $names = array_keys($accounts);

            for ($i = 1; $posted < 2500; $i++) {
                $currency = ['PKR', 'PKR', 'USD', 'EUR'][mt_rand(0, 3)];
                $entry = null;
                $undo = $entries !== [] && mt_rand(1, 20) === 1;

                if ($undo) {
                    $key = array_rand($entries);
                    [$entry, $lines] = $entries[$key];
                    $lines = array_map(fn ($l) => [$l[0], $l[1], -$l[2]], $lines);
                } else {
                    [$from, $to] = [$names[mt_rand(0, 8)], $names[mt_rand(0, 8)]];
                    $cents = mt_rand(1, 500000);
                    $tax = mt_rand(0, 1) ? intdiv($cents, 7) : 0;
                    $lines = [[$to, $currency, $cents], [$from, $currency, -($cents - $tax)], ['tax_payable', $currency, -$tax]];
                }

                $next = $model;
                $breaks = false;

                foreach ($lines as [$account, $c, $cents]) {
                    $next["{$account}|{$c}"] = ($next["{$account}|{$c}"] ?? 0) + $cents;
                    $breaks = $breaks || (in_array($account, $covered, true) && $cents * $sign($account) < 0 && $next["{$account}|{$c}"] * $sign($account) < 0);
                }

                try {
                    $entry = DB::transaction(function () use ($ledger, $undo, $entry, $lines, $accounts, $i) {
                        if ($undo) {
                            return $ledger->reverse($entry, 'test');
                        }

                        $posting = new Posting('test', $i, 'x', "Operation {$i}");

                        foreach ($lines as [$account, $c, $cents]) {
                            $posting->debit($account, Money::of(sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100), $c), $accounts[$account]);
                        }

                        return $ledger->post($posting);
                    });
                    $this->assertFalse($breaks, "Operation {$i} should have been refused.");
                } catch (DomainRuleViolation) {
                    $this->assertTrue($breaks, "Operation {$i} should have been accepted.");

                    continue;
                }

                $model = $next;
                $posted++;

                if ($undo) {
                    unset($entries[$key]);
                } else {
                    $entries[$i] = [$entry, $lines];
                }

                if ($posted % 500 === 0) {
                    foreach ($model as $key2 => $cents) {
                        [$account, $c] = explode('|', $key2);
                        $this->assertSame($cents, (int) str_replace('.', '', bcadd(DB::table('ledger_balances')->where('ledger_account_id', app(Accounts::class)->get($account)->id)->where('currency', $c)->value('amount') ?? '0', '0', 2)), "{$key2} after {$posted}");
                    }

                    $this->assertSame('0.0000', (string) DB::table('journal_lines')->selectRaw('SUM(base_debit) - SUM(base_credit) as d')->value('d'));
                }
            }

            $this->assertSame(2500, JournalEntry::query()->count());
            $audit = app(LedgerAudit::class)->run();
            $this->assertSame([[], [], []], array_column(array_slice($audit, 0, 3), 'problems'));
            // These entries stand for no parcel, which the last check notices.
            $this->assertNotSame([], $audit[3]['problems']);
            // An empty foreign balance has no value left in the base currency.
            $this->assertSame(0, DB::table('ledger_balances')->where('tenant_id', $tenant->id)->where('currency', '!=', 'PKR')->where('amount', 0)->where('base_amount', '!=', 0)->count());
        });
    }

    public function test_entries_cannot_be_changed_and_a_change_in_the_database_is_found(): void
    {
        $tenant = $this->tenant();
        $branch = $this->branch($tenant, 'LHE');
        $post = fn (int $n, string $amount) => $this->in($tenant, fn () => DB::transaction(fn () => app(Ledger::class)->post((new Posting('test', $n, 'x', "Entry {$n}"))->debit('branch_cash', Money::of($amount, 'PKR'), ['branch', $branch->id])->credit('other_income', Money::of($amount, 'PKR')))));
        $first = $post(1, '100');
        $post(2, '50');
        $this->assertSame($first->id, $post(1, '100')->id);

        foreach ([fn () => $first->update(['description' => 'x']), fn () => $first->delete(), fn () => $first->lines()->first()->update(['debit' => '1']), fn () => $first->lines()->first()->delete()] as $change) {
            $this->throws(LogicException::class, $tenant, $change);
        }

        $problems = fn () => $this->in($tenant, fn () => array_column(array_slice(app(LedgerAudit::class)->run(), 0, 3), 'problems'));
        $this->assertSame([[], [], []], $problems());

        foreach ([
            ['journal_lines', ['journal_entry_id' => $first->id, 'line_no' => 1], ['debit' => '900', 'base_debit' => '900']],
            ['journal_entries', ['id' => $first->id], ['description' => 'Something else']],
            ['ledger_balances', ['party_type' => 'branch'], ['amount' => '1']],
        ] as [$table, $where, $change]) {
            $before = (array) DB::table($table)->where($where)->first(array_keys($change));
            DB::table($table)->where($where)->update($change);
            $this->assertNotSame([[], [], []], $problems(), "A change in {$table} was not found.");
            DB::table($table)->where($where)->update($before);
        }

        $this->assertSame([[], [], []], $problems());
        DB::table('journal_lines')->where('journal_entry_id', '!=', $first->id)->delete();
        DB::table('journal_entries')->where('id', '!=', $first->id)->delete();
        $this->assertNotSame([], $problems()[0]);
    }

    public function test_closed_days_manual_entries_and_bank_transfers_in_two_currencies(): void
    {
        $tenant = $this->tenant();
        $branch = $this->branch($tenant, 'LHE');
        $owner = $this->owner($tenant);
        [$pkr, $usd, $capital] = $this->in($tenant, function () {
            app(Accounts::class)->install();
            ExchangeRate::create(['base_currency' => 'PKR', 'currency' => 'USD', 'rate' => '280', 'effective_on' => today()->subMonth()]);

            return [BankAccount::create(['name' => 'Main', 'bank_name' => 'HBL', 'account_number' => 'PK1', 'currency' => 'PKR']), BankAccount::create(['name' => 'Dollar', 'bank_name' => 'HBL', 'account_number' => 'PK2', 'currency' => 'USD']), LedgerAccount::query()->where('purpose', 'opening')->sole()];
        });
        $books = fn (Closure $do) => $this->in($tenant, fn () => $do(app(Books::class)));
        $bank = $this->in($tenant, fn () => app(Accounts::class)->get('bank'));
        $day = now('Asia/Karachi')->subDays(10)->toDateString();
        $lines = [['account' => $bank, 'holder' => $pkr, 'debit' => '300000', 'credit' => '0'], ['account' => $capital, 'holder' => null, 'debit' => '0', 'credit' => '300000']];
        $id = (string) Str::uuid();
        $entry = $books(fn ($b) => $b->enter($owner, $lines, 'PKR', 'Opening', $day, $id));
        $this->assertSame($entry->id, $books(fn ($b) => $b->enter($owner, $lines, 'PKR', 'Opening', $day, $id))->id);

        // 1,000 dollars cost 281,000 but are worth 280,000 at the day's rate.
        $books(fn ($b) => $b->moveBetweenBanks($owner, $pkr, $usd, '281000', '1000', $day, 'Dollars bought', (string) Str::uuid()));
        $balance = fn (string $of, string $currency) => $this->in($tenant, fn () => app(Ledger::class)->balance($of, $currency)->amount());
        $this->assertSame(['19000.0000', '1000.0000', '1000.0000'], [$balance('bank', 'PKR'), $balance('bank', 'USD'), $balance('exchange', 'PKR')]);
        $books(fn ($b) => $b->moveBetweenBanks($owner, $usd, $pkr, '1000', '285000', $day, 'Dollars sold', (string) Str::uuid()));
        $this->assertSame(['304000.0000', '0.0000', '-4000.0000'], [$balance('bank', 'PKR'), $balance('bank', 'USD'), $balance('exchange', 'PKR')]);
        $this->assertSame('0.0000', (string) DB::table('ledger_balances')->where('currency', 'USD')->value('base_amount'));

        $this->refused('kept by the program', $tenant, fn () => app(Books::class)->enter($owner, [['account' => app(Accounts::class)->get('receivables'), 'holder' => null, 'debit' => '5', 'credit' => '0'], $lines[1]], 'PKR', 'x', $day, (string) Str::uuid()));
        $this->refused('must be equal', $tenant, fn () => app(Books::class)->enter($owner, [$lines[0], [...$lines[1], 'credit' => '1']], 'PKR', 'x', $day, (string) Str::uuid()));
        $this->refused('in the future', $tenant, fn () => app(Books::class)->enter($owner, $lines, 'PKR', 'x', now('Asia/Karachi')->addDays(3)->toDateString(), (string) Str::uuid()));
        $this->in($tenant, fn () => app(Ledger::class)->close(now('Asia/Karachi')->subDays(5)->toDateString()));
        $this->refused('closed up to', $tenant, fn () => app(Books::class)->enter($owner, $lines, 'PKR', 'x', $day, (string) Str::uuid()));
        // A reversal has today's date, so it works for a closed day too, once.
        $reversal = $books(fn ($b) => $b->reverse($owner, $entry, 'Wrong amount'));
        $this->assertSame($reversal->id, $books(fn ($b) => $b->reverse($owner, $entry, 'Again'))->id);
        $this->assertSame('4000.0000', $balance('bank', 'PKR'));
        $this->refused('till of this branch', $tenant, fn () => app(Books::class)->enter($owner, [['account' => app(Accounts::class)->get('branch_cash'), 'holder' => $branch, 'debit' => '0', 'credit' => '1'], ['account' => $capital, 'holder' => null, 'debit' => '1', 'credit' => '0']], 'PKR', 'x', now('Asia/Karachi')->toDateString(), (string) Str::uuid()));
        $this->assertSame([[], [], [], []], $this->in($tenant, fn () => array_column(app(LedgerAudit::class)->run(), 'problems')));
    }

    private function throws(string $class, Tenant $tenant, Closure $action): void
    {
        try {
            $this->in($tenant, $action);
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);

            return;
        }

        $this->fail('Nothing was thrown.');
    }
}
