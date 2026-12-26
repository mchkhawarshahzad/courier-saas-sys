<?php

namespace App\Modules\Finance;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Finance\Models\FinanceSettings;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Finance\Models\PaymentAllocation;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\Happenings;
use App\Modules\Pricing\Quoter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Invoices for charges, and the notes that correct them. An issued document never changes. */
class Invoicing
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Numbers $numbers,
        private readonly Payments $payments,
        private readonly AuditLogger $audit,
        private readonly Happenings $happenings,
    ) {}

    /**
     * One invoice for the open charges of a merchant. Null when there are none.
     *
     * @param  array{until?: ?string, from?: ?string, period_key?: ?string, charges?: list<int>, note?: ?string, operation_id?: ?string, keep_credit?: bool}  $options
     */
    public function issue(Merchant $merchant, string $currency, ?User $actor, array $options = []): ?Invoice
    {
        return DB::transaction(function () use ($merchant, $currency, $actor, $options) {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($merchant->id);
            $done = match (true) {
                isset($options['operation_id']) => Invoice::query()->where('operation_id', $options['operation_id'])->first(),
                isset($options['period_key']) => Invoice::query()->where('merchant_id', $merchant->id)->where('currency', $currency)->where('period_key', $options['period_key'])->first(),
                default => null,
            };

            if ($done) {
                return $done;
            }

            $charges = MerchantCharge::query()->where('merchant_id', $merchant->id)->where('currency', $currency)->where('is_reversed', false)->whereNull('invoice_id')
                ->when(isset($options['charges']), fn ($q) => $q->whereKey($options['charges'] ?? []), fn ($q) => $q->whereDoesntHave('settled'))
                ->when($options['until'] ?? null, fn ($q, $day) => $q->where('charged_on', '<=', $day))->orderBy('charged_on')->orderBy('id')->lockForUpdate()->get();

            if ($charges->isEmpty()) {
                return null;
            }

            $sum = fn ($of, string $column) => $of->reduce(fn (Money $sum, MerchantCharge $c) => $sum->plus($c->money($column)), Money::zero($currency));
            $settings = FinanceSettings::current();
            $today = $this->ledger->today();
            $invoice = Invoice::create([
                'kind' => 'invoice', 'number' => $this->numbers->next('invoice'), 'merchant_id' => $merchant->id, 'currency' => $currency, 'issued_on' => $today,
                'due_on' => Carbon::parse($today)->addDays($merchant->payment_days ?? $settings->payment_days)->toDateString(), 'period_from' => $options['from'] ?? $charges->min('charged_on'), 'period_to' => $options['until'] ?? $charges->max('charged_on'),
                'period_key' => $options['period_key'] ?? null, 'net' => $sum($charges, 'net')->amount(), 'tax' => $sum($charges, 'tax')->amount(), 'total' => $sum($charges, 'amount')->amount(),
                // Paid from the prepaid balance when they were charged.
                'settled' => $sum($charges->where('is_prepaid', true), 'amount')->amount(), 'note' => $options['note'] ?? $settings->invoice_note, 'operation_id' => $options['operation_id'] ?? null, 'issued_by' => $actor?->id,
            ]);
            $invoice->items()->createMany($charges->values()->map(fn (MerchantCharge $c, int $i) => ['position' => $i + 1, 'merchant_charge_id' => $c->id, 'shipment_id' => $c->shipment_id, 'description' => $c->description, 'net' => $c->net, 'tax' => $c->tax, 'amount' => $c->amount])->all());
            MerchantCharge::query()->whereKey($charges->modelKeys())->update(['invoice_id' => $invoice->id]);
            $owed = $invoice->open();
            $party = ['merchant', $merchant->id];
            $this->ledger->post((new Posting('invoice', $invoice->id, 'issued', "Invoice {$invoice->number}"))->debit('receivables', $owed, $party)->credit('uninvoiced', $owed, $party));

            if (! ($options['keep_credit'] ?? false)) {
                $this->payments->useCredit($merchant, $currency);
            }

            $this->happenings->add('invoice.issued', $merchant->id, $invoice->id);

            return $invoice->refresh();
        }, attempts: 3);
    }

    /**
     * Lowers or raises an invoice.
     *
     * @param  string  $amount  with tax
     */
    public function note(User $actor, Invoice $invoice, string $kind, string $amount, string $reason, string $operationId): Invoice
    {
        return Once::make(Invoice::class, $operationId, function () use ($actor, $invoice, $kind, $amount, $reason, $operationId) {
            Merchant::query()->lockForUpdate()->findOrFail($invoice->merchant_id);

            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $total = Money::of($amount, $invoice->currency);

            if ($invoice->kind !== 'invoice') {
                throw new DomainRuleViolation(__('Correct the invoice itself, not a note.'));
            }

            if ($total->isZero() || $total->isNegative()) {
                throw new DomainRuleViolation(__('Enter an amount above zero.'));
            }

            // The same share of tax as the invoice.
            $tax = $invoice->money('total')->isZero() ? Money::zero($invoice->currency)
                : Quoter::round(BigDecimal::of($total->amount())->multipliedBy($invoice->tax)->dividedBy($invoice->total, 8, RoundingMode::HalfUp), $invoice->currency);
            $note = $kind === 'credit_note' ? $this->credit($invoice, $total->minus($tax), $tax, $reason, $actor, $operationId) : $this->debit($invoice, $total->minus($tax), $tax, $reason, $actor, $operationId);
            $this->audit->record('invoice.note', __(Invoice::KINDS[$kind])." {$note->number} for {$invoice->number}", $note, [], ['amount' => $total->format(), 'reason' => $reason]);

            return $note;
        });
    }

    /** Gives back a charge that is on an invoice already. Called inside the transaction that undoes the charge. */
    public function creditCharge(MerchantCharge $charge, User $actor, string $reason): Invoice
    {
        return $this->credit(Invoice::query()->lockForUpdate()->findOrFail($charge->invoice_id), $charge->money('net'), $charge->money('tax'), $reason, $actor, null, $charge);
    }

    private function credit(Invoice $invoice, Money $net, Money $tax, string $reason, ?User $actor, ?string $operationId, ?MerchantCharge $charge = null): Invoice
    {
        $total = $net->plus($tax);
        $before = Money::of((string) $invoice->notes()->where('kind', 'credit_note')->sum('total'), $invoice->currency);

        if ($invoice->money('total')->minus($before)->minus($total)->isNegative()) {
            throw new DomainRuleViolation(__('Credit notes cannot exceed the invoice of :amount.', ['amount' => $invoice->money('total')->format()]));
        }

        $applied = $invoice->open()->minus($total)->isNegative() ? $invoice->open() : $total;
        $note = $this->write($invoice, 'credit_note', $net, $tax, $reason, $actor, $operationId, $applied, $charge?->shipment_id);

        if (! $applied->isZero()) {
            PaymentAllocation::create(['invoice_id' => $invoice->id, 'credit_note_id' => $note->id, 'amount' => $applied->amount()]);
            $invoice->update(['settled' => $invoice->money('settled')->plus($applied)->amount()]);
        }

        $party = ['merchant', $invoice->merchant_id];
        $shipment = $charge?->shipment;
        // What was paid already becomes credit.
        $this->ledger->post((new Posting('invoice', $note->id, 'issued', "Credit note {$note->number} for {$invoice->number}"))
            ->debit($charge?->kind === 'return' ? 'return_income' : 'shipping_income', $net, null, $shipment?->origin_branch_id, $shipment?->service_type_id)->debit('tax_payable', $tax)
            ->credit('receivables', $applied, $party)->credit('merchant_credit', $total->minus($applied), $party));

        return $note;
    }

    private function debit(Invoice $invoice, Money $net, Money $tax, string $reason, User $actor, string $operationId): Invoice
    {
        $note = $this->write($invoice, 'debit_note', $net, $tax, $reason, $actor, $operationId, Money::zero($invoice->currency));
        $this->ledger->post((new Posting('invoice', $note->id, 'issued', "Debit note {$note->number} for {$invoice->number}"))
            ->debit('receivables', $net->plus($tax), ['merchant', $invoice->merchant_id])->credit('other_income', $net)->credit('tax_payable', $tax));

        return $note;
    }

    private function write(Invoice $invoice, string $kind, Money $net, Money $tax, string $reason, ?User $actor, ?string $operationId, Money $settled, ?int $shipmentId = null): Invoice
    {
        $note = Invoice::create([
            'kind' => $kind, 'number' => $this->numbers->next($kind), 'relates_to_id' => $invoice->id, 'merchant_id' => $invoice->merchant_id, 'currency' => $invoice->currency, 'issued_on' => $this->ledger->today(),
            'due_on' => $kind === 'debit_note' ? $invoice->due_on : null, 'net' => $net->amount(), 'tax' => $tax->amount(), 'total' => $net->plus($tax)->amount(), 'settled' => $settled->amount(), 'note' => $reason, 'operation_id' => $operationId, 'issued_by' => $actor?->id,
        ]);
        $note->items()->create(['position' => 1, 'shipment_id' => $shipmentId, 'description' => mb_substr($reason, 0, 191), 'net' => $net->amount(), 'tax' => $tax->amount(), 'amount' => $net->plus($tax)->amount()]);

        return $note;
    }
}
