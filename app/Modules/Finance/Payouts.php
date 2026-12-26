<?php

namespace App\Modules\Finance;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\Payout;
use App\Modules\Finance\Models\RiderEarning;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\Happenings;
use App\Modules\Riders\Models\Rider;
use Illuminate\Support\Facades\DB;

/**
 * Money that leaves the company. A bank transfer is ordered first and posted once the bank has carried it out;
 * the program never claims that a bank did so by itself. Cash is posted at once.
 */
class Payouts
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Numbers $numbers,
        private readonly BranchAccess $access,
        private readonly AuditLogger $audit,
        private readonly Happenings $happenings,
    ) {}

    /** Orders a transfer for all or part of an approved settlement. */
    public function order(User $actor, Settlement $settlement, Money $amount, BankAccount $from, MerchantBankAccount $to, string $operationId): Payout
    {
        return Once::make(Payout::class, $operationId, function () use ($actor, $settlement, $amount, $from, $to, $operationId) {
            $s = $this->payable($settlement, $amount);

            if ($to->merchant_id !== $s->merchant_id || $to->status !== 'checked') {
                throw new DomainRuleViolation(__('Money goes only to a bank account of the merchant that has been checked.'));
            }

            if ($from->currency !== $s->currency || $to->currency !== $s->currency) {
                throw new DomainRuleViolation(__('Both bank accounts must be kept in :currency.', ['currency' => $s->currency]));
            }

            return $this->write('settlement', $amount, 'ordered', $to->holder, $from, $actor, $operationId, ['settlement_id' => $s->id, 'merchant_id' => $s->merchant_id, 'merchant_bank_account_id' => $to->id]);
        });
    }

    /** The merchant collects the amount at a branch. */
    public function settlementInCash(User $actor, Settlement $settlement, Money $amount, Branch $from, string $receiver, string $operationId): Payout
    {
        return Once::make(Payout::class, $operationId, function () use ($actor, $settlement, $amount, $from, $receiver, $operationId) {
            $s = $this->payable($settlement, $amount);
            $payout = $this->write('settlement', $amount, 'paid', $receiver, $from, $actor, $operationId, ['settlement_id' => $s->id, 'merchant_id' => $s->merchant_id]);
            $this->post($payout);

            return $payout;
        });
    }

    /** The collected cash of a sender without an account. */
    public function sender(User $actor, CashCollection $collection, Branch|BankAccount $from, string $receiver, ?string $reference, string $operationId): Payout
    {
        return Once::make(Payout::class, $operationId, function () use ($actor, $collection, $from, $receiver, $reference, $operationId) {
            $c = CashCollection::query()->lockForUpdate()->findOrFail($collection->id);

            if ($c->merchant_id !== null || $c->money('cod_amount')->isZero() || ! in_array($c->state, CashCollection::COUNTED, true) || $c->payout()->exists()) {
                throw new DomainRuleViolation(__('This cash is not counted yet, or has been paid out already.'));
            }

            $payout = $this->write('sender', $c->money('cod_amount'), 'paid', $receiver, $from, $actor, $operationId, ['cash_collection_id' => $c->id, 'reference' => $reference]);
            $this->post($payout);

            return $payout;
        });
    }

    /** Everything a rider has earned and not received. */
    public function rider(User $actor, Rider $rider, Branch|BankAccount $from, ?string $reference, string $operationId): Payout
    {
        return Once::make(Payout::class, $operationId, function () use ($actor, $rider, $from, $reference, $operationId) {
            if ($rider->user_id === $actor->id) {
                throw new DomainRuleViolation(__('Someone else must pay you.'));
            }

            $earnings = RiderEarning::query()->where('rider_id', $rider->id)->where('is_reversed', false)->whereNull('payout_id')->lockForUpdate()->get();
            $currency = $rider->tenant->currency;
            $amount = $this->ledger->balance('rider_pay', $currency, $rider->id, lock: true);

            if ($amount->isZero() || $amount->isNegative()) {
                throw new DomainRuleViolation(__('There is nothing to pay to this rider.'));
            }

            $payout = $this->write('rider', $amount, 'paid', $rider->user->name, $from, $actor, $operationId, ['rider_id' => $rider->id, 'reference' => $reference]);
            RiderEarning::query()->whereKey($earnings->modelKeys())->update(['payout_id' => $payout->id]);
            $this->post($payout);

            return $payout;
        });
    }

    /** Prepaid money or an overpayment goes back to the merchant. */
    public function refund(User $actor, Merchant $merchant, Money $amount, Branch|BankAccount $from, ?string $reference, string $operationId): Payout
    {
        return Once::make(Payout::class, $operationId, function () use ($actor, $merchant, $amount, $from, $reference, $operationId) {
            Merchant::query()->lockForUpdate()->findOrFail($merchant->id);
            $this->assertAmount($amount);
            $payout = $this->write('refund', $amount, 'paid', $merchant->business_name, $from, $actor, $operationId, ['merchant_id' => $merchant->id, 'reference' => $reference]);
            $this->post($payout);

            return $payout;
        });
    }

    /** Compensation for somebody without an account of a merchant. */
    public function claim(User $actor, Money $amount, Branch|BankAccount $from, string $payee, ?string $reference, string $claim, string $operationId): Payout
    {
        return Once::make(Payout::class, $operationId, function () use ($actor, $amount, $from, $payee, $reference, $claim, $operationId) {
            $this->assertAmount($amount);
            $payout = $this->write('claim', $amount, 'paid', $payee, $from, $actor, $operationId, ['reference' => $reference, 'note' => $claim]);
            $this->post($payout);

            return $payout;
        });
    }

    /** The caller has locked the claim. */
    public function unclaim(User $actor, Payout $payout, string $reason): void
    {
        $p = $this->locked($payout);

        if ($p->branch_id !== null && ! $this->access->sees($actor, $p->branch_id)) {
            throw new DomainRuleViolation(__('You do not work at :branch.', ['branch' => $p->branch->name]));
        }

        $this->ledger->reverse(JournalEntry::query()->where('source_type', 'payout')->where('source_id', $p->id)->where('purpose', 'paid')->firstOrFail(), $reason);
        $p->update(['status' => 'failed', 'note' => mb_substr("{$p->note} {$reason}", 0, 500)]);
    }

    /** The bank has carried out the transfer. */
    public function confirm(User $actor, Payout $payout, string $reference, string $paidOn): void
    {
        DB::transaction(function () use ($actor, $payout, $reference, $paidOn) {
            $p = $this->locked($payout);

            if ($p->status !== 'ordered') {
                throw new DomainRuleViolation(__('This payout is not waiting for the bank.'));
            }

            $this->assertReference($reference);
            $p->update(['status' => 'paid', 'reference' => trim($reference), 'paid_on' => $paidOn]);
            $this->post($p);
            $this->audit->record('payout.paid', "Paid {$p->number}", $p, [], ['reference' => $reference, 'amount' => $p->money('amount')->format(), 'by' => $actor->name]);
            $payout->refresh();
        }, attempts: 3);
    }

    /** The bank refused the transfer or sent it back. The amount can be paid again. */
    public function fail(User $actor, Payout $payout, string $reason): void
    {
        DB::transaction(function () use ($actor, $payout, $reason) {
            $p = $this->locked($payout);

            if ($p->status === 'failed' || ($p->status === 'paid' && $p->bank_account_id === null)) {
                throw new DomainRuleViolation(__('Only a bank transfer can fail.'));
            }

            if ($p->kind === 'claim') {
                throw new DomainRuleViolation(__('This is compensation. Take it back on the claim.'));
            }

            if ($p->status === 'paid') {
                $this->ledger->reverse(JournalEntry::query()->where('source_type', 'payout')->where('source_id', $p->id)->where('purpose', 'paid')->firstOrFail(), $reason);
                RiderEarning::query()->where('payout_id', $p->id)->update(['payout_id' => null]);

                if ($p->settlement) {
                    $paid = $p->settlement->money('paid')->minus($p->money('amount'));
                    $p->settlement->update(['paid' => $paid->amount(), 'status' => $paid->isZero() ? 'approved' : 'part_paid', 'completed_at' => null]);
                }
            }

            $p->update(['status' => 'failed', 'note' => mb_substr(trim("{$p->note} {$reason}"), 0, 500)]);
            $this->audit->record('payout.failed', "Payout {$p->number} failed", $p, [], ['reason' => $reason, 'by' => $actor->name]);
            $payout->refresh();
        }, attempts: 3);
    }

    /** What can still be ordered or paid of a settlement. */
    public function rest(Settlement $settlement): Money
    {
        return $settlement->money('net')->minus(Money::of((string) $settlement->payouts()->where('status', '!=', 'failed')->sum('amount'), $settlement->currency));
    }

    private function payable(Settlement $settlement, Money $amount): Settlement
    {
        $s = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);
        $this->assertAmount($amount);

        if (! in_array($s->status, ['approved', 'part_paid'], true)) {
            throw new DomainRuleViolation(__('Only an approved settlement can be paid out.'));
        }

        if ($this->rest($s)->minus($amount)->isNegative()) {
            throw new DomainRuleViolation(__('Only :amount of this settlement is left to pay.', ['amount' => $this->rest($s)->format()]));
        }

        return $s;
    }

    /** @param  array<string, mixed>  $data */
    private function write(string $kind, Money $amount, string $status, string $payee, Branch|BankAccount $from, User $actor, string $operationId, array $data): Payout
    {
        $bank = $from instanceof BankAccount;

        if ($bank && $from->currency !== $amount->currency) {
            throw new DomainRuleViolation(__('This bank account is kept in :currency.', ['currency' => $from->currency]));
        }

        if (! $bank && ! $this->access->sees($actor, $from->id)) {
            throw new DomainRuleViolation(__('You do not work at :branch.', ['branch' => $from->name]));
        }

        if ($bank && $status === 'paid') {
            $this->assertReference($data['reference'] ?? '');
        } elseif (! $bank) {
            $data['reference'] = null;
        }

        $payout = Payout::create([...$data, 'number' => $this->numbers->next('payout'), 'kind' => $kind, 'payee' => mb_substr($payee, 0, 160), 'currency' => $amount->currency, 'amount' => $amount->amount(), 'status' => $status,
            $bank ? 'bank_account_id' : 'branch_id' => $from->id, 'paid_on' => $status === 'paid' ? $this->ledger->today() : null, 'operation_id' => $operationId, 'recorded_by' => $actor->id]);
        $this->audit->record("payout.{$status}", ($status === 'paid' ? 'Paid' : 'Ordered')." {$payout->number} to {$payee}", $payout, [], ['amount' => $amount->format()]);

        return $payout;
    }

    private function post(Payout $p): void
    {
        [$account, $party] = match ($p->kind) {
            'settlement' => ['settlements_payable', ['merchant', $p->merchant_id]],
            'sender' => ['cod_payable', ['sender', (int) $p->collection->shipment_id]],
            'rider' => ['rider_pay', ['rider', $p->rider_id]],
            'claim' => ['claims', null],
            default => ['merchant_credit', ['merchant', $p->merchant_id]],
        };
        $this->ledger->post((new Posting('payout', $p->id, 'paid', "Payout {$p->number} to {$p->payee}", $p->paid_on->toDateString()))
            ->debit($account, $p->money('amount'), $party)->credit($p->bank_account_id ? 'bank' : 'branch_cash', $p->money('amount'), $p->bank_account_id ? ['bank', $p->bank_account_id] : ['branch', $p->branch_id]));

        if ($p->kind === 'settlement') {
            $s = $p->settlement;
            $paid = $s->money('paid')->plus($p->money('amount'));
            $done = $paid->equals($s->money('net'));
            $s->update(['paid' => $paid->amount(), 'status' => $done ? 'completed' : 'part_paid', 'completed_at' => $done ? now() : null]);

            if ($done) {
                $this->happenings->add('settlement.completed', $s->merchant_id, $s->id);
            }
        }
    }

    private function locked(Payout $payout): Payout
    {
        // The settlement first, as when a payout is ordered.
        if ($payout->settlement_id !== null) {
            Settlement::query()->lockForUpdate()->findOrFail($payout->settlement_id);
        }

        return Payout::query()->with('settlement', 'collection')->lockForUpdate()->findOrFail($payout->id);
    }

    private function assertAmount(Money $amount): void
    {
        if ($amount->isZero() || $amount->isNegative()) {
            throw new DomainRuleViolation(__('Enter an amount above zero.'));
        }
    }

    private function assertReference(string $reference): void
    {
        if (trim($reference) === '') {
            throw new DomainRuleViolation(__('Enter the reference of the bank transfer.'));
        }

        if (Payout::query()->where('live_reference', trim($reference))->exists()) {
            throw new DomainRuleViolation(__('A payout with the reference :reference has been recorded already.', ['reference' => trim($reference)]));
        }
    }
}
