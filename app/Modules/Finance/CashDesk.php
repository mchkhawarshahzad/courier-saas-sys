<?php

namespace App\Modules\Finance;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashDifference;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Cash on its way: from riders to a till, and from a till to another branch or the bank. */
class CashDesk
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Numbers $numbers,
        private readonly BranchAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * A rider hands in the cash of these shipments, or all of it. It waits at the branch until it is counted.
     *
     * @param  list<string>|null  $shipments  public ids of collections
     */
    public function handOver(User $actor, Rider $rider, Branch $branch, string $currency, ?array $shipments, string $operationId): CashTransfer
    {
        return Once::make(CashTransfer::class, $operationId, function () use ($actor, $rider, $branch, $currency, $shipments, $operationId) {
            if ($actor->id !== $rider->user_id) {
                $this->assertBranch($actor, $branch);
            }

            $collections = CashCollection::query()->where('rider_id', $rider->id)->where('state', 'rider')->where('currency', $currency)
                ->when($shipments !== null, fn ($q) => $q->whereIn('ulid', $shipments))->orderBy('id')->lockForUpdate()->get();

            if ($collections->isEmpty() || ($shipments !== null && $collections->count() !== count(array_unique($shipments)))) {
                throw new DomainRuleViolation(__('Some of this cash has already been handed over. Load the page again.'));
            }

            $amount = $this->sum($collections, $currency);
            $transfer = CashTransfer::create([
                'number' => $this->numbers->next('cash'), 'kind' => 'handover', 'rider_id' => $rider->id, 'to_branch_id' => $branch->id, 'currency' => $currency, 'amount' => $amount->amount(),
                'operation_id' => $operationId, 'sent_by' => $actor->id, 'sent_at' => now(),
            ]);
            CashCollection::query()->whereKey($collections->modelKeys())->update(['state' => 'handed', 'handover_id' => $transfer->id]);
            $this->ledger->post((new Posting('transfer', $transfer->id, 'sent', "{$transfer->number}: {$rider->user->name} hands in"))
                ->debit('awaiting_count', $amount, ['branch', $branch->id])->credit('rider_cash', $amount, ['rider', $rider->id]));

            return $transfer;
        });
    }

    /** The branch has counted what the rider handed in. A difference stays open until someone decides about it. */
    public function count(User $actor, CashTransfer $transfer, string $counted, ?string $note = null): void
    {
        DB::transaction(function () use ($actor, $transfer, $counted, $note) {
            $t = $this->waiting($transfer, 'handover');

            if ($t->rider->user_id === $actor->id) {
                throw new DomainRuleViolation(__('Someone else must count your cash.'));
            }

            $this->assertBranch($actor, $t->to);

            $real = Money::of($counted, $t->currency);
            $this->assertNote($t, $real, $note);
            $t->update(['status' => 'received', 'counted' => $real->amount(), 'received_by' => $actor->id, 'received_at' => now(), 'note' => $note]);
            $t->collections()->update(['state' => 'branch', 'branch_id' => $t->to_branch_id]);
            $difference = $real->minus($t->money('amount'));
            $this->ledger->post((new Posting('transfer', $t->id, 'counted', "{$t->number}: counted"))
                ->debit('branch_cash', $real, ['branch', $t->to_branch_id])->debit('rider_differences', Money::zero($t->currency)->minus($difference), ['rider', $t->rider_id])
                ->credit('awaiting_count', $t->money('amount'), ['branch', $t->to_branch_id]));
            $this->difference($t, $difference, $t->to_branch_id, $note);
            $this->audit->record('cash.counted', "Counted {$t->number}", $t, [], ['expected' => $t->amount, 'counted' => $real->amount(), 'currency' => $t->currency]);
            $transfer->refresh();
        }, attempts: 3);
    }

    /** Cash leaves the till for another branch or the bank. The oldest collections it covers go with it. */
    public function send(User $actor, Branch $from, Branch|BankAccount $to, Money $amount, ?string $reference, ?string $note, string $operationId): CashTransfer
    {
        return Once::make(CashTransfer::class, $operationId, function () use ($actor, $from, $to, $amount, $reference, $note, $operationId) {
            $this->assertBranch($actor, $from);

            if ($amount->isZero() || $amount->isNegative()) {
                throw new DomainRuleViolation(__('Enter an amount above zero.'));
            }

            if ($to instanceof Branch ? $to->is($from) : $to->currency !== $amount->currency) {
                throw new DomainRuleViolation($to instanceof Branch ? __('Choose another branch.') : __('This bank account is kept in :currency.', ['currency' => $to->currency]));
            }

            $covered = [];
            $rest = $amount;

            foreach (CashCollection::query()->where('branch_id', $from->id)->where('state', 'branch')->where('currency', $amount->currency)->orderBy('id')->lockForUpdate()->get() as $c) {
                $left = $rest->minus($c->money('amount'));

                if ($left->isNegative()) {
                    break;
                }

                $covered[] = $c->id;
                $rest = $left;
            }

            $transfer = CashTransfer::create([
                'number' => $this->numbers->next('cash'), 'kind' => 'remittance', 'from_branch_id' => $from->id, 'to_branch_id' => $to instanceof Branch ? $to->id : null, 'bank_account_id' => $to instanceof Branch ? null : $to->id,
                'currency' => $amount->currency, 'amount' => $amount->amount(), 'reference' => $reference, 'note' => $note, 'operation_id' => $operationId, 'sent_by' => $actor->id, 'sent_at' => now(),
            ]);
            CashCollection::query()->whereKey($covered)->update(['state' => 'transit', 'remittance_id' => $transfer->id]);
            $this->ledger->post((new Posting('transfer', $transfer->id, 'sent', "{$transfer->number}: {$from->name} sends to {$to->name}"))
                ->debit('cash_in_transit', $amount, ['branch', $from->id])->credit('branch_cash', $amount, ['branch', $from->id]));
            $this->audit->record('cash.sent', "Sent {$transfer->number} to {$to->name}", $transfer, [], ['amount' => $amount->format(), 'reference' => $reference]);

            return $transfer;
        });
    }

    /** The receiving branch, or finance for the bank, confirms what arrived. */
    public function receive(User $actor, CashTransfer $transfer, string $counted, ?string $note = null): void
    {
        DB::transaction(function () use ($actor, $transfer, $counted, $note) {
            $t = $this->waiting($transfer, 'remittance');

            if ($t->sent_by === $actor->id) {
                throw new DomainRuleViolation(__('Someone other than the sender must confirm the arrival.'));
            }

            if ($t->to_branch_id !== null) {
                $this->assertBranch($actor, $t->to);
            } elseif (! $actor->hasPermission('finance.post')) {
                throw new DomainRuleViolation(__('Only the finance team confirms money at the bank.'));
            }

            $real = Money::of($counted, $t->currency);
            $this->assertNote($t, $real, $note);
            $t->update(['status' => 'received', 'counted' => $real->amount(), 'received_by' => $actor->id, 'received_at' => now(), 'note' => trim("{$t->note} {$note}") ?: null]);
            $t->collections()->update(['state' => 'reconciled']);
            $difference = $real->minus($t->money('amount'));
            $this->ledger->post((new Posting('transfer', $t->id, 'counted', "{$t->number}: arrived"))
                ->debit($t->to_branch_id ? 'branch_cash' : 'bank', $real, $t->to_branch_id ? ['branch', $t->to_branch_id] : ['bank', $t->bank_account_id])
                ->debit('cash_differences', Money::zero($t->currency)->minus($difference), null, $t->from_branch_id)->credit('cash_in_transit', $t->money('amount'), ['branch', $t->from_branch_id]));
            $this->difference($t, $difference, $t->from_branch_id, $note);
            $this->audit->record('cash.received', "Confirmed {$t->number}", $t, [], ['sent' => $t->amount, 'counted' => $real->amount(), 'currency' => $t->currency]);
            $transfer->refresh();
        }, attempts: 3);
    }

    /** @return array<string, string> what can be decided about a difference */
    public static function decisions(CashDifference $difference): array
    {
        return match (true) {
            $difference->rider_id === null => ['explained' => 'Note the reason'],
            $difference->isShort() => ['paid' => 'The rider has paid it in', 'deducted' => 'Take it from the rider’s pay', 'written_off' => 'Write it off'],
            default => ['returned' => 'Give it back to the rider', 'kept' => 'Keep it as income'],
        };
    }

    public function decide(User $actor, CashDifference $difference, string $decision, ?string $note): void
    {
        DB::transaction(function () use ($actor, $difference, $decision, $note) {
            $d = CashDifference::query()->with('rider', 'branch', 'transfer')->lockForUpdate()->findOrFail($difference->id);

            if ($d->status !== 'open' || ! isset(self::decisions($d)[$decision])) {
                throw new DomainRuleViolation(__('This difference has been decided already.'));
            }

            $this->assertBranch($actor, $d->branch);

            if ($d->rider?->user_id === $actor->id) {
                throw new DomainRuleViolation(__('Someone else must decide about your cash.'));
            }

            if (in_array($decision, ['written_off', 'explained', 'kept'], true) && blank($note)) {
                throw new DomainRuleViolation(__('Give the reason.'));
            }

            $d->update(['status' => $decision, 'note' => mb_substr(trim("{$d->note} {$note}"), 0, 500) ?: null, 'decided_by' => $actor->id, 'decided_at' => now()]);

            if ($d->rider_id !== null) {
                // Above zero when money is missing.
                $missing = Money::zero($d->currency)->minus($d->money('amount'));
                [$account, $party, $branch] = match ($decision) {
                    'paid', 'returned' => ['branch_cash', ['branch', $d->branch_id], null],
                    'deducted' => ['rider_pay', ['rider', $d->rider_id], null],
                    default => ['cash_differences', null, $d->branch_id],
                };
                $this->ledger->post((new Posting('difference', $d->id, 'decided', "{$d->transfer->number}: difference {$decision}"))
                    ->debit($account, $missing, $party, $branch)->credit('rider_differences', $missing, ['rider', $d->rider_id]));
            }

            $this->audit->record('cash.difference', "Decided on the difference of {$d->transfer->number}", $d, [], ['decision' => $decision, 'amount' => $d->money('amount')->format(), 'note' => $note]);
            $difference->refresh();
        }, attempts: 3);
    }

    private function difference(CashTransfer $transfer, Money $difference, int $branch, ?string $note): void
    {
        if (! $difference->isZero()) {
            CashDifference::create(['cash_transfer_id' => $transfer->id, 'rider_id' => $transfer->rider_id, 'branch_id' => $branch, 'currency' => $transfer->currency, 'amount' => $difference->amount(), 'note' => $note]);
        }
    }

    private function assertNote(CashTransfer $transfer, Money $real, ?string $note): void
    {
        if ($real->isNegative()) {
            throw new DomainRuleViolation(__('Enter the amount you counted.'));
        }

        if (blank($note) && ! $real->equals($transfer->money('amount'))) {
            throw new DomainRuleViolation(__('You counted :counted, but :expected is expected. Count again, or explain the difference in the note.', ['counted' => $real->format(), 'expected' => $transfer->money('amount')->format()]));
        }
    }

    private function waiting(CashTransfer $transfer, string $kind): CashTransfer
    {
        $locked = CashTransfer::query()->with('rider.user', 'to', 'from', 'bankAccount')->lockForUpdate()->findOrFail($transfer->id);

        return $locked->status === 'sent' && $locked->kind === $kind ? $locked : throw new DomainRuleViolation(__(':number has been counted already.', ['number' => $locked->number]));
    }

    private function assertBranch(User $actor, Branch $branch): void
    {
        if (! $this->access->sees($actor, $branch->id)) {
            throw new DomainRuleViolation(__('You do not work at :branch.', ['branch' => $branch->name]));
        }
    }

    /** @param  Collection<int, CashCollection>  $collections */
    private function sum(Collection $collections, string $currency): Money
    {
        return $collections->reduce(fn (Money $sum, CashCollection $c) => $sum->plus($c->money('amount')), Money::zero($currency));
    }
}
