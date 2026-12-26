<?php

namespace App\Modules\Finance;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierInvoice;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/** Expenses, bank transfers and entries by hand. */
class Books
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Numbers $numbers,
        private readonly Accounts $accounts,
        private readonly BranchAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  array{description: string, spent_on: string, currency: string, net: string, tax?: ?string, reference?: ?string, file_id?: ?int}  $data */
    public function spend(User $actor, LedgerAccount $account, ?Branch $branch, ?Supplier $supplier, Branch|BankAccount|null $from, array $data, string $operationId): Expense
    {
        return Once::make(Expense::class, $operationId, function () use ($actor, $account, $branch, $supplier, $from, $data, $operationId) {
            [$net, $tax] = [Money::of($data['net'], $data['currency']), Money::of($data['tax'] ?? '0', $data['currency'])];
            $total = $net->plus($tax);

            if ($account->type !== 'expense' || ! in_array($account->purpose, [null, 'carrier_costs', 'claims'], true) || ! $account->is_active) {
                throw new DomainRuleViolation(__('Choose an expense account.'));
            }

            if ($net->isNegative() || $tax->isNegative() || $total->isZero()) {
                throw new DomainRuleViolation(__('Enter an amount above zero.'));
            }

            if ($from === null && $supplier === null) {
                throw new DomainRuleViolation(__('Choose the supplier who waits for the money.'));
            }

            $this->assertSource($actor, $from, $data['currency']);
            $expense = Expense::create([
                'number' => $this->numbers->next('expense'), 'ledger_account_id' => $account->id, 'branch_id' => $branch ? $branch->id : ($from instanceof Branch ? $from->id : null), 'supplier_id' => $supplier?->id, 'description' => $data['description'], 'spent_on' => $data['spent_on'],
                'currency' => $data['currency'], 'net' => $net->amount(), 'tax' => $tax->amount(), 'amount' => $total->amount(), 'paid_from' => $from === null ? 'unpaid' : ($from instanceof Branch ? 'cash' : 'bank'), 'bank_account_id' => $from instanceof BankAccount ? $from->id : null,
                'reference' => $data['reference'] ?? null, 'paid_on' => $from === null ? null : $data['spent_on'], 'stored_file_id' => $data['file_id'] ?? null, 'operation_id' => $operationId, 'recorded_by' => $actor->id,
            ]);
            [$credit, $party] = $from === null ? ['suppliers', ['supplier', $supplier->id]] : $this->source($from);
            $this->ledger->post((new Posting('expense', $expense->id, 'spent', "{$expense->number}: {$expense->description}", $data['spent_on']))
                ->debit($account, $net, null, $expense->branch_id)->debit('tax_payable', $tax)->credit($credit, $total, $party));

            return $expense;
        });
    }

    /** Pays a bill that was recorded as not paid yet. */
    public function payBill(User $actor, Expense $expense, Branch|BankAccount $from, ?string $reference, string $paidOn): void
    {
        DB::transaction(function () use ($actor, $expense, $from, $reference, $paidOn) {
            $e = Expense::query()->lockForUpdate()->findOrFail($expense->id);

            if ($e->paid_from !== 'unpaid' || $e->is_reversed || $e->paid_on !== null) {
                throw new DomainRuleViolation(__('This bill has been paid already.'));
            }

            $this->assertSource($actor, $from, $e->currency);
            [$credit, $party] = $this->source($from);
            $e->update(['paid_on' => $paidOn, 'reference' => $reference ?? $e->reference, 'bank_account_id' => $from instanceof BankAccount ? $from->id : null]);
            $this->ledger->post((new Posting('expense', $e->id, 'paid', "{$e->number} paid", $paidOn))->debit('suppliers', $e->money('amount'), ['supplier', $e->supplier_id])->credit($credit, $e->money('amount'), $party));
            $expense->refresh();
        }, attempts: 3);
    }

    public function undoExpense(User $actor, Expense $expense, string $reason): void
    {
        DB::transaction(function () use ($expense, $reason) {
            $e = Expense::query()->lockForUpdate()->findOrFail($expense->id);

            if ($e->is_reversed) {
                throw new DomainRuleViolation(__('This expense has been reversed already.'));
            }

            if (CarrierInvoice::query()->where('expense_id', $e->id)->where('state', 'posted')->exists()) {
                throw new DomainRuleViolation(__('It belongs to the invoice of a carrier. Discard that instead.'));
            }

            $e->update(['is_reversed' => true]);
            JournalEntry::query()->where('source_type', 'expense')->where('source_id', $e->id)->orderByDesc('id')->get()->each(fn ($entry) => $this->ledger->reverse($entry, $reason));
            $this->audit->record('expense.reversed', "Reversed expense {$e->number}", $e, [], ['reason' => $reason]);
            $expense->refresh();
        }, attempts: 3);
    }

    /** Between two bank accounts of the company. In two currencies both amounts are entered as the bank booked them. */
    public function moveBetweenBanks(User $actor, BankAccount $from, BankAccount $to, string $out, string $in, string $date, string $description, string $operationId): JournalEntry
    {
        if ($from->is($to)) {
            throw new DomainRuleViolation(__('Choose two different bank accounts.'));
        }

        [$left, $arrived] = [Money::of($out, $from->currency), Money::of($in, $to->currency)];

        if ($left->isNegative() || $left->isZero() || $arrived->isNegative() || $arrived->isZero() || ($from->currency === $to->currency && ! $left->equals($arrived))) {
            throw new DomainRuleViolation(__('Enter both amounts. In the same currency they are equal.'));
        }

        return $this->manual($actor, 'bank_transfer', $operationId, $description, $date, fn (Posting $p) => $p->debit('bank', $arrived, ['bank', $to->id])->credit('bank', $left, ['bank', $from->id]));
    }

    /**
     * An entry by hand. Accounts kept per merchant, rider or supplier are left to the screens that keep them right.
     *
     * @param  list<array{account: LedgerAccount, holder: Branch|BankAccount|null, debit: string, credit: string}>  $lines
     */
    public function enter(User $actor, array $lines, string $currency, string $description, string $date, string $operationId): JournalEntry
    {
        $sum = Money::zero($currency);

        foreach ($lines as $line) {
            $party = $line['account']->party;

            if (! $line['account']->is_active || ($party !== null && ! in_array($line['account']->purpose, ['bank', 'branch_cash'], true))) {
                throw new DomainRuleViolation(__('":account" is kept by the program. Use the screen for it.', ['account' => $line['account']->name]));
            }

            if ($party === 'bank' ? ! $line['holder'] instanceof BankAccount : ($party === 'branch' && ! $line['holder'] instanceof Branch)) {
                throw new DomainRuleViolation(__('Choose which bank account or branch.'));
            }

            if ($line['holder'] instanceof BankAccount && $line['holder']->currency !== $currency) {
                throw new DomainRuleViolation(__('This bank account is kept in :currency.', ['currency' => $line['holder']->currency]));
            }

            [$debit, $credit] = [Money::of($line['debit'], $currency), Money::of($line['credit'], $currency)];

            if ($debit->isNegative() || $credit->isNegative() || $debit->isZero() === $credit->isZero()) {
                throw new DomainRuleViolation(__('Every line has either a debit or a credit.'));
            }

            $sum = $sum->plus($debit)->minus($credit);
        }

        if (count($lines) < 2 || ! $sum->isZero()) {
            throw new DomainRuleViolation(__('Debits and credits must be equal.'));
        }

        return $this->manual($actor, 'manual', $operationId, $description, $date, function (Posting $p) use ($lines, $currency) {
            foreach ($lines as $line) {
                $party = $line['holder'] ? [$line['holder'] instanceof Branch ? 'branch' : 'bank', $line['holder']->id] : null;
                $p->debit($line['account'], Money::of($line['debit'], $currency), $party)->credit($line['account'], Money::of($line['credit'], $currency), $party);
            }
        });
    }

    /** Only entries made by hand; the others are undone where they came from. */
    public function reverse(User $actor, JournalEntry $entry, string $reason): JournalEntry
    {
        if (! in_array($entry->source_type, ['manual', 'bank_transfer'], true)) {
            throw new DomainRuleViolation(__('This entry was made by the program. Undo what it belongs to instead.'));
        }

        return DB::transaction(function () use ($actor, $entry, $reason) {
            $reversal = $this->ledger->reverse($entry, $reason);
            $this->audit->record('ledger.reversed', "Reversed entry {$entry->number}", $entry, [], ['reason' => $reason, 'by' => $actor->name]);

            return $reversal;
        }, attempts: 3);
    }

    private function manual(User $actor, string $type, string $operationId, string $description, string $date, callable $lines): JournalEntry
    {
        return DB::transaction(function () use ($actor, $type, $operationId, $description, $date, $lines) {
            $lines($posting = new Posting($type, 0, $operationId, $description, $date));
            $entry = $this->ledger->post($posting);
            $this->audit->record('ledger.posted', "Posted entry {$entry->number} by hand", $entry, [], ['description' => $description, 'by' => $actor->name]);

            return $entry;
        }, attempts: 3);
    }

    /** @return array{0: LedgerAccount, 1: array{0: string, 1: int}} */
    private function source(Branch|BankAccount $from): array
    {
        return $from instanceof Branch ? [$this->accounts->get('branch_cash'), ['branch', $from->id]] : [$this->accounts->get('bank'), ['bank', $from->id]];
    }

    private function assertSource(User $actor, Branch|BankAccount|null $from, string $currency): void
    {
        if ($from instanceof BankAccount && $from->currency !== $currency) {
            throw new DomainRuleViolation(__('This bank account is kept in :currency.', ['currency' => $from->currency]));
        }

        if ($from instanceof Branch && ! $this->access->sees($actor, $from->id)) {
            throw new DomainRuleViolation(__('You do not work at :branch.', ['branch' => $from->name]));
        }
    }
}
