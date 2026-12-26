<?php

namespace App\Modules\Finance;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentAllocation;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\Happenings;
use Illuminate\Support\Facades\DB;

/** Money from merchants. It raises their credit first; the credit then pays invoices, the oldest first. */
class Payments
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Numbers $numbers,
        private readonly BranchAccess $access,
        private readonly AuditLogger $audit,
        private readonly Happenings $happenings,
    ) {}

    /** @param  array{reference?: ?string, received_on?: ?string, note?: ?string}  $data */
    public function record(User $actor, Merchant $merchant, Money $amount, Branch|BankAccount $into, array $data, string $operationId): Payment
    {
        return Once::make(Payment::class, $operationId, function () use ($actor, $merchant, $amount, $into, $data, $operationId) {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($merchant->id);

            if ($amount->isZero() || $amount->isNegative()) {
                throw new DomainRuleViolation(__('Enter an amount above zero.'));
            }

            $bank = $into instanceof BankAccount;
            $reference = trim($data['reference'] ?? '') ?: null;

            if ($bank && $into->currency !== $amount->currency) {
                throw new DomainRuleViolation(__('This bank account is kept in :currency.', ['currency' => $into->currency]));
            }

            if ($bank && $reference === null) {
                throw new DomainRuleViolation(__('Enter the reference of the bank transfer.'));
            }

            if (! $bank && ! $this->access->sees($actor, $into->id)) {
                throw new DomainRuleViolation(__('You do not work at :branch.', ['branch' => $into->name]));
            }

            if ($reference !== null && Payment::query()->where('method', $bank ? 'bank' : 'cash')->where('live_reference', $reference)->exists()) {
                throw new DomainRuleViolation(__('A payment with the reference :reference has been recorded already.', ['reference' => $reference]));
            }

            $payment = Payment::create([
                'number' => $this->numbers->next('payment'), 'merchant_id' => $merchant->id, 'method' => $bank ? 'bank' : 'cash', 'currency' => $amount->currency, 'amount' => $amount->amount(),
                'branch_id' => $bank ? null : $into->id, 'bank_account_id' => $bank ? $into->id : null, 'reference' => $reference, 'received_on' => $data['received_on'] ?? $this->ledger->today(),
                'note' => $data['note'] ?? null, 'operation_id' => $operationId, 'recorded_by' => $actor->id,
            ]);
            $this->ledger->post((new Posting('payment', $payment->id, 'received', "Payment {$payment->number} of {$merchant->business_name}", $payment->received_on->toDateString()))
                ->debit($bank ? 'bank' : 'branch_cash', $amount, [$bank ? 'bank' : 'branch', $into->id])->credit('merchant_credit', $amount, ['merchant', $merchant->id]));
            $this->useCredit($merchant, $amount->currency);
            $this->happenings->add('payment.received', $merchant->id, $payment->id);

            return $payment->refresh();
        });
    }

    /** Compensation becomes credit of the merchant, which pays open invoices first. */
    public function compensate(User $actor, Merchant $merchant, Money $amount, string $claim, string $operationId): Payment
    {
        return Once::make(Payment::class, $operationId, function () use ($actor, $merchant, $amount, $claim, $operationId) {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($merchant->id);
            $payment = Payment::create([
                'number' => $this->numbers->next('payment'), 'merchant_id' => $merchant->id, 'method' => 'claim', 'currency' => $amount->currency, 'amount' => $amount->amount(), 'reference' => $claim,
                'received_on' => $this->ledger->today(), 'operation_id' => $operationId, 'recorded_by' => $actor->id,
            ]);
            $this->ledger->post((new Posting('payment', $payment->id, 'compensation', "Compensation {$claim} for {$merchant->business_name}"))
                ->debit('claims', $amount)->credit('merchant_credit', $amount, ['merchant', $merchant->id]));
            $this->useCredit($merchant, $amount->currency);

            return $payment->refresh();
        });
    }

    /** The caller has locked the claim. */
    public function uncompensate(Payment $payment, string $reason): void
    {
        Merchant::query()->lockForUpdate()->findOrFail($payment->merchant_id);
        $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
        $this->undo($payment, $reason);
        $this->ledger->post((new Posting('payment', $payment->id, 'withdrawn', "Compensation {$payment->reference} taken back: {$reason}"))
            ->debit('merchant_credit', $payment->money('amount'), ['merchant', $payment->merchant_id])->credit('claims', $payment->money('amount')));
    }

    /**
     * What a settlement keeps back pays the invoices in it. The settlement has raised the credit already.
     *
     * @param  array<int, Money>  $invoices  amount by invoice id
     */
    public function fromSettlement(User $actor, Settlement $settlement, array $invoices): void
    {
        $total = array_reduce($invoices, fn (Money $sum, Money $m) => $sum->plus($m), Money::zero($settlement->currency));

        if ($total->isZero()) {
            return;
        }

        $payment = Payment::create([
            'number' => $this->numbers->next('payment'), 'merchant_id' => $settlement->merchant_id, 'method' => 'cod', 'currency' => $settlement->currency, 'amount' => $total->amount(), 'reference' => $settlement->number,
            'received_on' => $this->ledger->today(), 'operation_id' => $settlement->operation_id, 'recorded_by' => $actor->id,
        ]);

        foreach ($invoices as $id => $amount) {
            $this->allocate($payment, Invoice::query()->lockForUpdate()->findOrFail($id), $amount);
        }
    }

    /** Sets free credit against open invoices. The caller holds the lock on the merchant. */
    public function useCredit(Merchant $merchant, string $currency): void
    {
        $credit = $this->ledger->balance('merchant_credit', $currency, $merchant->id, lock: true);
        $invoices = Invoice::query()->where('merchant_id', $merchant->id)->where('currency', $currency)->open()->orderBy('due_on')->orderBy('id')->lockForUpdate()->get();

        if ($invoices->isEmpty() || $credit->isZero() || $credit->isNegative()) {
            return;
        }

        $sources = [
            ...Payment::query()->where('merchant_id', $merchant->id)->where('currency', $currency)->where('is_reversed', false)->whereColumn('allocated', '<', 'amount')->orderBy('id')->lockForUpdate()->get(),
            ...Invoice::query()->where('merchant_id', $merchant->id)->where('currency', $currency)->where('kind', 'credit_note')->whereColumn('settled', '<', 'total')->orderBy('id')->lockForUpdate()->get(),
        ];

        foreach ($invoices as $invoice) {
            foreach ($sources as $source) {
                $free = $source instanceof Payment ? $source->free() : $source->money('total')->minus($source->money('settled'));
                $use = array_reduce([$free, $invoice->open()], fn (Money $least, Money $m) => $m->minus($least)->isNegative() ? $m : $least, $credit);

                if (! $use->isZero()) {
                    $this->allocate($source, $invoice, $use);
                    $credit = $credit->minus($use);
                }
            }
        }
    }

    /** A cheque bounced, or it was a mistake. The invoices are open again. */
    public function reverse(User $actor, Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($actor, $payment, $reason) {
            Merchant::query()->lockForUpdate()->findOrFail($payment->merchant_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->is_reversed || in_array($payment->method, ['cod', 'claim'], true)) {
                throw new DomainRuleViolation(__(match (true) {
                    $payment->is_reversed => 'This payment has been reversed already.',
                    $payment->method === 'claim' => 'This is compensation. Take it back on the claim.',
                    default => 'This payment belongs to a settlement. Discard the settlement instead.',
                }));
            }

            if ($payment->branch_id !== null && ! $this->access->sees($actor, $payment->branch_id)) {
                throw new DomainRuleViolation(__('You do not work at :branch.', ['branch' => $payment->branch->name]));
            }

            $this->undo($payment, $reason);
            $bank = $payment->bank_account_id !== null;
            $this->ledger->post((new Posting('payment', $payment->id, 'reversed', "Payment {$payment->number} reversed: {$reason}"))
                ->debit('merchant_credit', $payment->money('amount'), ['merchant', $payment->merchant_id])->credit($bank ? 'bank' : 'branch_cash', $payment->money('amount'), $bank ? ['bank', $payment->bank_account_id] : ['branch', $payment->branch_id]));
            $this->audit->record('payment.reversed', "Reversed payment {$payment->number}", $payment, [], ['reason' => $reason, 'amount' => $payment->money('amount')->format()]);
        }, attempts: 3);
    }

    /** Takes a payment off its invoices. */
    public function undo(Payment $payment, string $reason): void
    {
        foreach ($payment->allocations()->where('is_reversed', false)->lockForUpdate()->get() as $allocation) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($allocation->invoice_id);
            $amount = Money::of($allocation->amount, $payment->currency);
            $allocation->update(['is_reversed' => true]);
            $invoice->update(['settled' => $invoice->money('settled')->minus($amount)->amount()]);
            $party = ['merchant', $payment->merchant_id];
            $this->ledger->post((new Posting('allocation', $allocation->id, 'undone', "{$payment->number} taken off {$invoice->number}: {$reason}"))->debit('receivables', $amount, $party)->credit('merchant_credit', $amount, $party));
        }

        $payment->update(['is_reversed' => true, 'allocated' => '0']);
    }

    private function allocate(Payment|Invoice $source, Invoice $invoice, Money $amount): void
    {
        if ($invoice->open()->minus($amount)->isNegative()) {
            throw new DomainRuleViolation(__('Less than :amount is open on :number.', ['amount' => $amount->format(), 'number' => $invoice->number]));
        }

        $allocation = PaymentAllocation::create(['invoice_id' => $invoice->id, $source instanceof Payment ? 'payment_id' : 'credit_note_id' => $source->id, 'amount' => $amount->amount()]);
        $column = $source instanceof Payment ? 'allocated' : 'settled';
        $source->update([$column => $source->money($column)->plus($amount)->amount()]);
        $invoice->update(['settled' => $invoice->money('settled')->plus($amount)->amount()]);
        $party = ['merchant', $invoice->merchant_id];
        $this->ledger->post((new Posting('allocation', $allocation->id, 'applied', "{$source->number} pays {$invoice->number}"))->debit('merchant_credit', $amount, $party)->credit('receivables', $amount, $party));
    }
}
