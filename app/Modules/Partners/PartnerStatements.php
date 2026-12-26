<?php

namespace App\Modules\Partners;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Numbers;
use App\Modules\Finance\Once;
use App\Modules\Finance\Posting;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\CommissionEntry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use Illuminate\Support\Facades\DB;

/** Commissions put together for payment. One person prepares, another approves; then it is paid once. */
class PartnerStatements
{
    public function __construct(private readonly Ledger $ledger, private readonly Numbers $numbers, private readonly AuditLogger $audit, private readonly BranchAccess $access) {}

    /** @param  array{amount: ?string, note: ?string}  $adjustment  below zero is kept back */
    public function prepare(User $actor, Partner $partner, string $currency, string $through, array $adjustment, string $operationId): PartnerStatement
    {
        return Once::make(PartnerStatement::class, $operationId, function () use ($actor, $partner, $currency, $through, $adjustment, $operationId) {
            Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $entries = CommissionEntry::query()->where('partner_id', $partner->id)->where('currency', $currency)->whereNull('statement_id')->whereDate('earned_on', '<=', $through)->orderBy('id')->lockForUpdate()->get();
            $extra = Money::of($adjustment['amount'] ?? '0', $currency);

            if ($entries->isEmpty() && $extra->isZero()) {
                throw new DomainRuleViolation(__('Nothing was earned up to that day that is not in a statement already.'));
            }

            $sum = $entries->reduce(fn (Money $sum, CommissionEntry $e) => $sum->plus($e->money()), Money::zero($currency));
            $net = $sum->plus($extra);

            if ($net->isNegative() || $net->isZero()) {
                throw new DomainRuleViolation(__('The total is :amount, so there is nothing to pay. It stays open for the next statement.', ['amount' => $net->format()]));
            }

            $statement = PartnerStatement::create([
                'number' => $this->numbers->next('statement'), 'partner_id' => $partner->id, 'currency' => $currency, 'through' => $through, 'commissions' => $sum->amount(), 'adjustment' => $extra->amount(),
                'adjustment_note' => $extra->isZero() ? null : $adjustment['note'], 'net' => $net->amount(), 'operation_id' => $operationId, 'prepared_by' => $actor->id,
            ]);
            CommissionEntry::query()->whereKey($entries->modelKeys())->update(['statement_id' => $statement->id]);
            $this->audit->record('partner_statement.prepared', "Prepared statement {$statement->number}", $statement, [], ['partner' => $partner->name, 'net' => $net->format()]);

            return $statement;
        });
    }

    public function approve(User $actor, PartnerStatement $statement): void
    {
        DB::transaction(function () use ($actor, $statement) {
            $s = $this->locked($statement, ['prepared']);

            if ($s->prepared_by === $actor->id) {
                throw new DomainRuleViolation(__('You prepared this, so someone else must approve it.'));
            }

            $s->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->ledger->post((new Posting('partner_statement', $s->id, 'adjusted', "Adjustment in {$s->number}: {$s->adjustment_note}"))
                ->debit('partner_commission', $s->money('adjustment'))->credit('partner_payable', $s->money('adjustment'), ['partner', $s->partner_id]));
            $this->audit->record('partner_statement.approved', "Approved statement {$s->number}", $s, ['status' => 'prepared'], ['status' => 'approved']);
        });
    }

    public function discard(PartnerStatement $statement): void
    {
        DB::transaction(function () use ($statement) {
            $s = $this->locked($statement, ['prepared', 'approved']);
            $entry = JournalEntry::query()->where('source_type', 'partner_statement')->where('source_id', $s->id)->where('purpose', 'adjusted')->first();
            $entry && $this->ledger->reverse($entry, __('Statement discarded'));
            $before = $s->status;
            $s->entries()->reorder()->update(['statement_id' => null]);
            $s->update(['status' => 'void']);
            $this->audit->record('partner_statement.discarded', "Discarded statement {$s->number}", $s, ['status' => $before], ['status' => 'void']);
        });
    }

    /** From a bank account with the reference of the transfer, or out of a till: a franchise keeps it from the cash it holds. */
    public function pay(User $actor, PartnerStatement $statement, Branch|BankAccount $from, ?string $reference): void
    {
        DB::transaction(function () use ($actor, $statement, $from, $reference) {
            $s = $this->locked($statement, ['approved']);

            if ($from instanceof Branch && ! $this->access->sees($actor, $from->id)) {
                throw new DomainRuleViolation(__('Choose a till or bank account.'));
            }

            if ($from instanceof BankAccount && $from->currency !== $s->currency) {
                throw new DomainRuleViolation(__('That bank account is kept in :currency.', ['currency' => $from->currency]));
            }

            $s->update(['status' => 'paid', 'paid_by' => $actor->id, 'paid_at' => now(), 'reference' => $reference, $from instanceof Branch ? 'paid_branch_id' : 'paid_bank_id' => $from->id]);
            $this->ledger->post((new Posting('partner_statement', $s->id, 'paid', "Paid statement {$s->number}"))
                ->debit('partner_payable', $s->money('net'), ['partner', $s->partner_id])
                ->credit($from instanceof Branch ? 'branch_cash' : 'bank', $s->money('net'), [$from instanceof Branch ? 'branch' : 'bank', $from->id], $from instanceof Branch ? $from->id : null));
            $this->audit->record('partner_statement.paid', "Paid statement {$s->number}", $s, ['status' => 'approved'], ['status' => 'paid', 'reference' => $reference]);
        });
    }

    /** @param  list<string>  $states */
    private function locked(PartnerStatement $statement, array $states): PartnerStatement
    {
        $s = PartnerStatement::query()->lockForUpdate()->findOrFail($statement->id);

        if (! in_array($s->status, $states, true)) {
            throw new DomainRuleViolation(__('Someone else changed this statement in the meantime. Load the page again.'));
        }

        return $s;
    }
}
