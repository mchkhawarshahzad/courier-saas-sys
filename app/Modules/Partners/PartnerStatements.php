<?php

namespace App\Modules\Partners;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierInvoice;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Numbers;
use App\Modules\Finance\Once;
use App\Modules\Finance\Posting;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\CommissionEntry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Commissions put together for payment. One person prepares, another approves; then it is paid once. */
class PartnerStatements
{
    public function __construct(private readonly Ledger $ledger, private readonly Numbers $numbers, private readonly AuditLogger $audit, private readonly BranchAccess $access, private readonly TenantContext $context) {}

    /** @return Collection<string, array{commissions: Money, charges: Money, collected: Money, net: Money}> what is in no statement yet, by currency */
    public function open(Partner $partner): Collection
    {
        $sum = fn ($query, string $column) => $query->where('partner_id', $partner->id)->groupBy('currency')->selectRaw("currency, SUM({$column}) as v")->toBase()->pluck('v', 'currency');
        $commissions = $sum(CommissionEntry::query()->whereNull('statement_id'), 'amount');
        $charges = $sum(CarrierInvoice::query()->where('state', 'posted')->whereNull('partner_statement_id'), 'accepted');
        $collected = $sum(CashCollection::query()->where('state', 'partner')->whereNull('partner_statement_id'), 'amount');

        return $commissions->keys()->merge($charges->keys())->merge($collected->keys())->unique()->mapWithKeys(function (string $c) use ($commissions, $charges, $collected) {
            [$a, $b, $d] = array_map(fn ($v) => Money::of((string) ($v[$c] ?? '0'), $c), [$commissions, $charges, $collected]);

            return [$c => ['commissions' => $a, 'charges' => $b, 'collected' => $d, 'net' => $a->plus($b)->minus($d)]];
        });
    }

    /** @param  array{amount: ?string, note: ?string}  $adjustment  below zero is kept back */
    public function prepare(User $actor, Partner $partner, string $currency, string $through, array $adjustment, string $operationId): PartnerStatement
    {
        return Once::make(PartnerStatement::class, $operationId, function () use ($actor, $partner, $currency, $through, $adjustment, $operationId) {
            Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $entries = CommissionEntry::query()->where('partner_id', $partner->id)->where('currency', $currency)->whereNull('statement_id')->whereDate('earned_on', '<=', $through)->orderBy('id')->lockForUpdate()->get();
            $until = CarbonImmutable::parse($through, $this->context->tenantOrFail()->timezone)->endOfDay()->utc();
            $invoices = CarrierInvoice::query()->where('partner_id', $partner->id)->where('currency', $currency)->where('state', 'posted')->whereNull('partner_statement_id')->whereDate('posted_on', '<=', $through)->lockForUpdate()->get();
            $cash = CashCollection::query()->where('partner_id', $partner->id)->where('currency', $currency)->where('state', 'partner')->whereNull('partner_statement_id')->where('collected_at', '<=', $until)->lockForUpdate()->get();
            $extra = Money::of($adjustment['amount'] ?? '0', $currency);

            if ($entries->isEmpty() && $invoices->isEmpty() && $cash->isEmpty() && $extra->isZero()) {
                throw new DomainRuleViolation(__('Nothing was earned up to that day that is not in a statement already.'));
            }

            $sum = $entries->reduce(fn (Money $sum, CommissionEntry $e) => $sum->plus($e->money()), Money::zero($currency));
            $charges = $invoices->reduce(fn (Money $sum, CarrierInvoice $i) => $sum->plus($i->money('accepted')), Money::zero($currency));
            $collected = $cash->reduce(fn (Money $sum, CashCollection $c) => $sum->plus($c->money('amount')), Money::zero($currency));
            $net = $sum->plus($charges)->plus($extra)->minus($collected);

            // With cash of ours in their hands the partner pays us, or nobody has to pay.
            if ($cash->isEmpty() && ($net->isNegative() || $net->isZero())) {
                throw new DomainRuleViolation(__('The total is :amount, so there is nothing to pay. It stays open for the next statement.', ['amount' => $net->format()]));
            }

            $statement = PartnerStatement::create([
                'number' => $this->numbers->next('statement'), 'partner_id' => $partner->id, 'currency' => $currency, 'through' => $through, 'commissions' => $sum->amount(), 'charges' => $charges->amount(), 'collected' => $collected->amount(), 'adjustment' => $extra->amount(),
                'adjustment_note' => $extra->isZero() ? null : $adjustment['note'], 'net' => $net->amount(), 'operation_id' => $operationId, 'prepared_by' => $actor->id,
            ]);
            CommissionEntry::query()->whereKey($entries->modelKeys())->update(['statement_id' => $statement->id]);
            CarrierInvoice::query()->whereKey($invoices->modelKeys())->update(['partner_statement_id' => $statement->id]);
            CashCollection::query()->whereKey($cash->modelKeys())->update(['partner_statement_id' => $statement->id]);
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

            $done = $s->money('net')->isZero();
            $s->update(['status' => $done ? 'paid' : 'approved', 'paid_at' => $done ? now() : null, 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->ledger->post((new Posting('partner_statement', $s->id, 'adjusted', "Adjustment in {$s->number}: {$s->adjustment_note}"))
                ->debit('partner_commission', $s->money('adjustment'))->credit('partner_payable', $s->money('adjustment'), ['partner', $s->partner_id]));
            $this->ledger->post((new Posting('partner_statement', $s->id, 'offset', "Cash collected by the partner, set off in {$s->number}"))
                ->debit('partner_payable', $s->money('collected'), ['partner', $s->partner_id])->credit('partner_cash', $s->money('collected'), ['partner', $s->partner_id]));
            $done && $s->collections()->reorder()->update(['state' => 'reconciled']);
            $this->audit->record('partner_statement.approved', "Approved statement {$s->number}", $s, ['status' => 'prepared'], ['status' => 'approved']);
        });
    }

    public function discard(PartnerStatement $statement): void
    {
        DB::transaction(function () use ($statement) {
            $s = $this->locked($statement, ['prepared', 'approved']);
            JournalEntry::query()->where('source_type', 'partner_statement')->where('source_id', $s->id)->whereIn('purpose', ['adjusted', 'offset'])->get()->each(fn (JournalEntry $e) => $this->ledger->reverse($e, __('Statement discarded')));
            $before = $s->status;
            $s->entries()->reorder()->update(['statement_id' => null]);
            $s->invoices()->reorder()->update(['partner_statement_id' => null]);
            $s->collections()->reorder()->update(['partner_statement_id' => null]);
            $s->update(['status' => 'void']);
            $this->audit->record('partner_statement.discarded', "Discarded statement {$s->number}", $s, ['status' => $before], ['status' => 'void']);
        });
    }

    /**
     * From a bank account with the reference of the transfer, or out of a till: a franchise keeps it from the cash it holds.
     * Below zero the partner pays us, and the money goes the other way.
     */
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
            // Now the cash the partner collected is with us, so merchants can be paid.
            $s->collections()->reorder()->update(['state' => 'reconciled']);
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
