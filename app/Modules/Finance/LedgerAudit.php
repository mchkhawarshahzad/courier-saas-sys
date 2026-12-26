<?php

namespace App\Modules\Finance;

use App\Modules\Finance\Models\JournalEntry;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Checks the ledger against itself and against the records it stands for. Reads only. */
class LedgerAudit
{
    public function __construct(private readonly TenantContext $context, private readonly Accounts $accounts) {}

    /** @return list<array{check: string, problems: list<string>}> */
    public function run(): array
    {
        // One moment of the books, whatever is posted meanwhile.
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return DB::transaction(fn () => [
            ['check' => __('Entries are numbered without gaps and unchanged since they were posted'), 'problems' => $this->chain()],
            ['check' => __('Debits equal credits in every entry'), 'problems' => $this->entries()],
            ['check' => __('Balances equal the sum of their entries'), 'problems' => $this->balances()],
            ['check' => __('Balances equal the parcels, invoices and transfers behind them'), 'problems' => $this->records()],
        ]);
    }

    /** @return list<string> */
    private function chain(): array
    {
        $problems = [];
        $hash = str_repeat('0', 64);
        $number = 0;

        foreach (JournalEntry::query()->with('lines')->orderBy('number')->lazy(500) as $entry) {
            $number++;

            if ($entry->number !== $number) {
                $problems[] = __('Entry :number is missing.', ['number' => $number]);
                $number = $entry->number;
            }

            if ($entry->previous_hash !== $hash || ! hash_equals($entry->hash, hash('sha256', $entry->previous_hash.Ledger::fingerprint($entry)))) {
                $problems[] = __('Entry :number was changed after it was posted.', ['number' => $entry->number]);
            }

            $hash = $entry->hash;
        }

        $head = DB::table('ledger_heads')->where('tenant_id', $this->context->idOrFail())->first();

        if ($head && ((int) $head->last_number !== $number || $head->last_hash !== $hash)) {
            $problems[] = __('The last entry is missing or was replaced.');
        }

        return $problems;
    }

    /** @return list<string> */
    private function entries(): array
    {
        return $this->lines()->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->groupBy('e.number')->havingRaw('SUM(l.base_debit) <> SUM(l.base_credit)')->orderBy('e.number')->limit(50)->pluck('e.number')
            ->map(fn ($n) => __('Entry :number does not balance.', ['number' => $n]))->all();
    }

    /** @return list<string> */
    private function balances(): array
    {
        $posted = $this->lines()->groupBy('ledger_account_id', 'party_type', 'party_id', 'currency')
            ->selectRaw("CONCAT_WS('|', ledger_account_id, COALESCE(party_type, ''), COALESCE(party_id, 0), currency) as k, SUM(debit) - SUM(credit) as a, SUM(base_debit) - SUM(base_credit) as b")->get()->keyBy('k');
        $held = DB::table('ledger_balances')->where('tenant_id', $this->context->idOrFail())->selectRaw("CONCAT_WS('|', ledger_account_id, party_type, party_id, currency) as k, amount as a, base_amount as b")->get()->keyBy('k');
        $names = DB::table('ledger_accounts')->where('tenant_id', $this->context->idOrFail())->pluck('name', 'id');
        $problems = [];

        foreach ($posted->keys()->merge($held->keys())->unique() as $key) {
            [$p, $h] = [$posted[$key] ?? null, $held[$key] ?? null];

            if (! BigDecimal::of($p->a ?? '0')->isEqualTo($h->a ?? '0') || ! BigDecimal::of($p->b ?? '0')->isEqualTo($h->b ?? '0')) {
                [$account, $party, $id, $currency] = explode('|', $key);
                $problems[] = __(':account (:party): the balance is :held, its entries add up to :posted.', ['account' => $names[(int) $account], 'party' => trim("{$party} {$id} {$currency}"), 'held' => $h->a ?? '0', 'posted' => $p->a ?? '0']);
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function records(): array
    {
        $tenant = $this->context->idOrFail();
        $on = fn (string $table) => DB::table($table)->where("{$table}.tenant_id", $tenant);
        $by = fn ($query, string $party, string $sum) => $query->groupBy($party, 'currency')->selectRaw("CONCAT({$party}, '|', currency) as k, {$sum} as v")->pluck('v', 'k')->all();
        $live = fn ($q) => $q->where('merchant_charges.is_reversed', false)->where('is_prepaid', false)->whereNull('invoice_id');
        $collected = fn (array $states) => $on('cash_collections')->whereIn('state', $states);

        $expected = [
            'rider_cash' => ['rider', $by($collected(['rider']), 'rider_id', 'SUM(amount)')],
            // Cash of statements that are approved is set off against what we owe.
            'partner_cash' => ['partner', $by($collected(['partner'])->whereNotExists(fn ($q) => $q->from('partner_statements as s')->whereColumn('s.id', 'cash_collections.partner_statement_id')->where('s.status', 'approved')), 'partner_id', 'SUM(amount)')],
            'awaiting_count' => ['branch', $by($on('cash_transfers')->where('kind', 'handover')->where('status', 'sent'), 'to_branch_id', 'SUM(amount)')],
            'cash_in_transit' => ['branch', $by($on('cash_transfers')->where('kind', 'remittance')->where('status', 'sent'), 'from_branch_id', 'SUM(amount)')],
            'rider_differences' => ['rider', $by($on('cash_differences')->whereNotNull('rider_id')->where('status', 'open'), 'rider_id', '-SUM(amount)')],
            'uninvoiced' => ['merchant', $by($live($on('merchant_charges')), 'merchant_id', 'SUM(amount)')],
            'receivables' => ['merchant', $by($on('invoices')->where('kind', '!=', 'credit_note'), 'merchant_id', 'SUM(total - settled)')],
            'reserved' => ['merchant', $by($on('shipments')->where('is_reserved', true), 'merchant_id', '-SUM(total_amount)')],
            'settlements_payable' => ['merchant', $by($on('settlements')->whereIn('status', ['approved', 'part_paid']), 'merchant_id', '-SUM(net - paid)')],
            // What riders and counters collected, less what approved settlements and payouts took.
            'cod_payable' => ['merchant', $by($on('cash_collections')->where('state', '!=', 'reversed')->whereNotNull('merchant_id')
                ->whereNotExists(fn ($q) => $q->from('settlement_items as i')->join('settlements as s', 's.id', '=', 'i.settlement_id')->whereColumn('i.live_cash_collection', 'cash_collections.id')->whereIn('s.status', ['approved', 'part_paid', 'completed'])), 'merchant_id', '-SUM(cod_amount)')],
            // Everything earned or charged and not taken back, and what was added by hand, less cash set off and what was paid.
            'partner_payable' => ['partner', $by(DB::query()->fromSub($on('commission_entries')->select('partner_id', 'currency')->selectRaw('-amount as v')
                ->unionAll($on('carrier_invoices')->where('state', 'posted')->whereNotNull('partner_id')->select('partner_id', 'currency')->selectRaw('-accepted as v'))
                ->unionAll($on('partner_statements')->where('status', 'approved')->select('partner_id', 'currency')->selectRaw('collected - adjustment as v'))
                ->unionAll($on('partner_statements')->where('status', 'paid')->select('partner_id', 'currency')->selectRaw('net + collected - adjustment as v')), 'x'), 'partner_id', 'SUM(v)')],
            'suppliers' => ['supplier', $by($on('expenses')->where('paid_from', 'unpaid')->whereNull('paid_on')->where('is_reversed', false), 'supplier_id', '-SUM(amount)')],
        ];
        $problems = [];

        foreach ($expected as $purpose => [$party, $values]) {
            $account = $this->accounts->get($purpose);
            $held = $on('ledger_balances')->where('ledger_account_id', $account->id)->where('party_type', $party)->selectRaw("CONCAT(party_id, '|', currency) as k, amount as v")->pluck('v', 'k')->all();

            foreach (array_unique([...array_keys($values), ...array_keys($held)]) as $key) {
                if (! BigDecimal::of($values[$key] ?? '0')->isEqualTo($held[$key] ?? '0')) {
                    $problems[] = __(':account (:party): the ledger has :held, the records :expected.', ['account' => $account->name, 'party' => $party.' '.str_replace('|', ' ', $key), 'held' => $held[$key] ?? '0', 'expected' => $values[$key] ?? '0']);
                }
            }
        }

        return $problems;
    }

    private function lines(): Builder
    {
        return DB::table('journal_lines as l')->where('l.tenant_id', $this->context->idOrFail());
    }
}
