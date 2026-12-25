<?php

namespace App\Modules\Finance;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\FinanceSettings;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Collected cash, less what the merchant owes. One person prepares, another approves; then it is paid out. */
class Settlements
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Numbers $numbers,
        private readonly Invoicing $invoicing,
        private readonly Payments $payments,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Collected for merchants, held by the company, and in no settlement.
     *
     * @return Builder<CashCollection>
     */
    public static function ready(): Builder
    {
        return CashCollection::query()->whereNotNull('cash_collections.merchant_id')->where('kind', 'delivery')->where('cod_amount', '>', 0)
            ->whereIn('state', FinanceSettings::current()->settle_after === 'reconciled' ? ['reconciled'] : CashCollection::COUNTED)->whereDoesntHave('settled');
    }

    /**
     * @param  array{collections?: ?list<string>, charges?: bool, invoices?: bool, adjustments?: list<array{description: string, amount: string}>, note?: ?string, batch?: ?string}  $options  an adjustment below zero is kept back
     */
    public function prepare(?User $actor, Merchant $merchant, string $currency, array $options, string $operationId): Settlement
    {
        return Once::make(Settlement::class, $operationId, function () use ($actor, $merchant, $currency, $options, $operationId) {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($merchant->id);

            $chosen = $options['collections'] ?? null;
            $collections = self::ready()->with('shipment')->where('merchant_id', $merchant->id)->where('currency', $currency)->when($chosen !== null, fn ($q) => $q->whereIn('ulid', $chosen))->orderBy('id')->lockForUpdate()->get();

            if ($chosen !== null && $collections->count() !== count(array_unique($chosen))) {
                throw new DomainRuleViolation(__('Some of these collections were settled in the meantime. Load the page again.'));
            }

            if ($collections->isEmpty()) {
                throw new DomainRuleViolation(__('There is no collected cash to settle.'));
            }

            $zero = Money::zero($currency);
            $items = [];
            $gross = $deductions = $zero;

            foreach ($collections as $c) {
                $gross = $gross->plus($c->money('cod_amount'));
                $items[] = ['kind' => 'collection', 'cash_collection_id' => $c->id, 'description' => $c->shipment->tracking_no, 'amount' => $c->cod_amount];
            }

            foreach ($options['adjustments'] ?? [] as $adjustment) {
                $amount = Money::of($adjustment['amount'], $currency);
                $amount->isNegative() ? $deductions = $deductions->minus($amount) : $gross = $gross->plus($amount);

                if (! $amount->isZero()) {
                    $items[] = ['kind' => 'adjustment', 'description' => mb_substr($adjustment['description'], 0, 191), 'amount' => $amount->amount()];
                }
            }

            if ($gross->minus($deductions)->isNegative()) {
                throw new DomainRuleViolation(__('The deductions are higher than the collected cash.'));
            }

            // The oldest first, as long as the cash covers them. The others stay open.
            if ($options['invoices'] ?? true) {
                foreach (Invoice::query()->where('merchant_id', $merchant->id)->where('currency', $currency)->open()->orderBy('due_on')->orderBy('id')->lockForUpdate()->get() as $invoice) {
                    $rest = $gross->minus($deductions);
                    $use = $rest->minus($invoice->open())->isNegative() ? $rest : $invoice->open();

                    if (! $use->isZero()) {
                        $deductions = $deductions->plus($use);
                        $items[] = ['kind' => 'invoice', 'invoice_id' => $invoice->id, 'description' => $invoice->number, 'amount' => $zero->minus($use)->amount()];
                    }
                }
            }

            if ($options['charges'] ?? true) {
                foreach (MerchantCharge::query()->where('merchant_id', $merchant->id)->where('currency', $currency)->where('is_prepaid', false)->open()->orderBy('id')->lockForUpdate()->get() as $charge) {
                    if (! $gross->minus($deductions)->minus($charge->money('amount'))->isNegative()) {
                        $deductions = $deductions->plus($charge->money('amount'));
                        $items[] = ['kind' => 'charge', 'merchant_charge_id' => $charge->id, 'description' => $charge->description, 'amount' => $zero->minus($charge->money('amount'))->amount()];
                    }
                }
            }

            $settlement = Settlement::create([
                'number' => $this->numbers->next('settlement'), 'batch' => $options['batch'] ?? null, 'merchant_id' => $merchant->id, 'currency' => $currency, 'gross' => $gross->amount(), 'deductions' => $deductions->amount(), 'net' => $gross->minus($deductions)->amount(),
                'note' => $options['note'] ?? null, 'operation_id' => $operationId, 'prepared_by' => $actor?->id,
            ]);
            $settlement->items()->createMany($items);
            $this->audit->record('settlement.prepared', "Prepared settlement {$settlement->number}", $settlement, [], ['merchant' => $merchant->business_name, 'net' => $settlement->money('net')->format()]);

            return $settlement;
        });
    }

    /**
     * Settlements for every merchant of a cycle that has cash ready.
     *
     * @return array{0: string, 1: int} number of the batch, settlements in it
     */
    public function prepareBatch(?User $actor, ?string $cycle, string $operationId): array
    {
        $done = Settlement::query()->where('operation_id', $this->part($operationId, 0))->value('batch');

        if ($done) {
            return [$done, Settlement::query()->where('batch', $done)->count()];
        }

        $batch = DB::transaction(fn () => $this->numbers->next('batch'));
        $rows = self::ready()->when($actor, fn ($q) => $q->visibleTo($actor))->when($cycle, fn ($q) => $q->whereIn('merchant_id', Merchant::query()->where('settlement_cycle', $cycle)->select('id')))->select('merchant_id', 'currency')->distinct()->orderBy('merchant_id')->orderBy('currency')->toBase()->get();

        foreach ($rows as $i => $row) {
            $this->prepare($actor, Merchant::query()->findOrFail($row->merchant_id), $row->currency, ['batch' => $batch], $this->part($operationId, $i));
        }

        return [$batch, $rows->count()];
    }

    public function approve(User $actor, Settlement $settlement): void
    {
        DB::transaction(function () use ($actor, $settlement) {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($settlement->merchant_id);
            $s = Settlement::query()->with('items.collection', 'items.charge', 'items.invoice')->lockForUpdate()->findOrFail($settlement->id);

            if ($s->status !== 'prepared') {
                throw new DomainRuleViolation(__('This settlement is not waiting for approval.'));
            }

            if ($s->prepared_by === $actor->id) {
                throw new DomainRuleViolation(__('Someone other than the person who prepared it must approve.'));
            }

            $zero = Money::zero($s->currency);
            $of = fn (string $kind) => $s->items->where('kind', $kind);
            $sum = fn ($items) => $items->reduce(fn (Money $sum, $i) => $sum->plus(Money::of($i->amount, $s->currency)), $zero);

            if ($of('collection')->contains(fn ($i) => ! in_array($i->collection->state, CashCollection::COUNTED, true)) || $of('charge')->contains(fn ($i) => $i->charge->is_reversed || $i->charge->invoice_id !== null)
                || $of('invoice')->contains(fn ($i) => $i->invoice->open()->plus(Money::of($i->amount, $s->currency))->isNegative())) {
                throw new DomainRuleViolation(__('Something in this settlement has changed since. Discard it and prepare a new one.'));
            }

            $complete = $s->money('net')->isZero();
            $s->update(['status' => $complete ? 'completed' : 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'completed_at' => $complete ? now() : null]);
            $party = ['merchant', $merchant->id];
            $kept = $zero->minus($sum($of('charge')))->minus($sum($of('invoice')));
            $this->ledger->post((new Posting('settlement', $s->id, 'approved', "Settlement {$s->number}"))
                ->debit('cod_payable', $sum($of('collection')), $party)->debit('adjustments', $sum($of('adjustment')))->credit('merchant_credit', $kept, $party)->credit('settlements_payable', $s->money('net'), $party));

            $pay = [];

            foreach ($of('invoice') as $item) {
                $pay[$item->invoice_id] = $zero->minus(Money::of($item->amount, $s->currency));
            }

            if ($of('charge')->isNotEmpty()) {
                $invoice = $this->invoiceFor($merchant, $s, $of('charge')->pluck('merchant_charge_id')->all(), $actor);
                $pay[$invoice->id] = $invoice->open();
            }

            $this->payments->fromSettlement($actor, $s, array_filter($pay, fn (Money $m) => ! $m->isZero()));
            $this->audit->record('settlement.approved', "Approved settlement {$s->number}", $s, [], ['net' => $s->money('net')->format()]);
            $settlement->refresh();
        }, attempts: 3);
    }

    /** Before anything is paid. What it contained can be settled again. */
    public function discard(User $actor, Settlement $settlement, string $reason): void
    {
        DB::transaction(function () use ($actor, $settlement, $reason) {
            Merchant::query()->lockForUpdate()->findOrFail($settlement->merchant_id);
            $s = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);

            if (! in_array($s->status, ['prepared', 'approved'], true) || $s->payouts()->where('status', '!=', 'failed')->exists()) {
                throw new DomainRuleViolation(__('This settlement cannot be discarded: money has been ordered or paid out.'));
            }

            if ($s->status === 'approved') {
                if (! $actor->hasPermission('settlements.approve')) {
                    throw new DomainRuleViolation(__('Only someone who approves settlements can discard an approved one.'));
                }

                if ($payment = Payment::query()->where('operation_id', $s->operation_id)->where('method', 'cod')->first()) {
                    $this->payments->undo($payment, $reason);
                }

                $this->ledger->reverse(Models\JournalEntry::query()->where('source_type', 'settlement')->where('source_id', $s->id)->where('purpose', 'approved')->firstOrFail(), $reason);
            }

            $s->items()->update(['is_void' => true]);
            $s->update(['status' => 'void', 'note' => mb_substr(trim("{$s->note} {$reason}"), 0, 500)]);
            $this->audit->record('settlement.discarded', "Discarded settlement {$s->number}", $s, [], ['reason' => $reason]);
            $settlement->refresh();
        }, attempts: 3);
    }

    /** @param  list<int>  $charges */
    private function invoiceFor(Merchant $merchant, Settlement $settlement, array $charges, User $actor): Invoice
    {
        // Issued without touching the credit the settlement has just made for it.
        return $this->invoicing->issue($merchant, $settlement->currency, $actor, ['charges' => $charges, 'keep_credit' => true])
            ?? throw new DomainRuleViolation(__('Something in this settlement has changed since. Discard it and prepare a new one.'));
    }

    private function part(string $operationId, int $index): string
    {
        return Uuid::uuid5($operationId, "part:{$index}")->toString();
    }
}
