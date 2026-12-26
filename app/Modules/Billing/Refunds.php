<?php

namespace App\Modules\Billing;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Gateways\Declined;
use App\Modules\Billing\Gateways\Stripe;
use App\Modules\Billing\Gateways\Unreachable;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformInvoiceLine;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\PlatformRefund;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/** Money back to a company, line by line, so that the revenue of each plan and add-on stays right. */
class Refunds
{
    public function __construct(private readonly Stripe $stripe, private readonly AuditLogger $audit) {}

    /**
     * @param  array<int, string>  $amounts  line id => amount with tax
     */
    public function make(PlatformPayment $payment, array $amounts, string $reason, string $operationId, ?string $reference = null): PlatformRefund
    {
        $refund = DB::transaction(function () use ($payment, $amounts, $reason, $operationId, $reference) {
            Tenant::query()->whereKey($payment->tenant_id)->lockForUpdate()->first();

            if ($known = PlatformRefund::query()->where('operation_id', $operationId)->first()) {
                return $known;
            }

            return $this->write($payment, $amounts, $reason, $operationId, $payment->method === 'stripe' ? 'asking' : 'done', $payment->method === 'stripe' ? null : $reference);
        });

        return $refund->state === 'asking' && $refund->wasRecentlyCreated ? $this->ask($refund) : $refund;
    }

    /** Asks the gateway, or asks again with the same key after a lost answer. */
    public function ask(PlatformRefund $refund): PlatformRefund
    {
        if (! in_array($refund->state, ['asking', 'unsure'], true)) {
            throw new DomainRuleViolation('This refund is finished.');
        }

        try {
            // Stripe forgets a key after a day, so a second question first looks whether the refund is there.
            $answer = match (true) {
                $refund->reference !== null => $this->stripe->refunded($refund->reference),
                $refund->wasRecentlyCreated => null,
                default => $this->stripe->refundOf($refund->payment->reference, $refund->ulid),
            } ?? $this->stripe->refund($refund->payment->reference, $refund->money(), $refund->ulid);
            $this->report($refund, (string) $answer['status'], (string) $answer['id'], data_get($answer, 'failure_reason'));
        } catch (Unreachable $e) {
            $refund->update(['state' => 'unsure', 'problem' => mb_substr($e->getMessage(), 0, 500)]);
        } catch (Declined $e) {
            $this->report($refund, 'failed', null, $e->getMessage());
        }

        return $refund->refresh();
    }

    /**
     * Stripe tells about a refund: one of ours, or one made on its own site.
     *
     * @param  array<string, mixed>  $told
     */
    public function reported(array $told): string
    {
        $refund = PlatformRefund::query()->where('ulid', (string) data_get($told, 'metadata.refund'))->first() ?? PlatformRefund::query()->where('reference', (string) $told['id'])->first();

        if (! $refund) {
            $payment = PlatformPayment::query()->where('operation_key', 'stripe:'.data_get($told, 'payment_intent'))->first();

            if (! $payment || in_array($told['status'] ?? null, ['failed', 'canceled'], true)) {
                return 'Not a payment of ours';
            }

            $refund = DB::transaction(function () use ($payment, $told) {
                Tenant::query()->whereKey($payment->tenant_id)->lockForUpdate()->first();

                return PlatformRefund::query()->where('reference', (string) $told['id'])->first()
                    ?? $this->write($payment, $this->spread($payment->invoice, Stripe::money((int) $told['amount'], $payment->currency)), 'Made on the site of Stripe', substr(hash('sha256', (string) $told['id']), 0, 36), 'asking', (string) $told['id'], strict: false);
            });
        }

        $this->report($refund, (string) $told['status'], (string) $told['id'], data_get($told, 'failure_reason'));

        return 'Refund '.$refund->refresh()->state;
    }

    private function report(PlatformRefund $refund, string $status, ?string $reference, ?string $problem): void
    {
        DB::transaction(function () use ($refund, $status, $reference, $problem) {
            Tenant::query()->whereKey($refund->tenant_id)->lockForUpdate()->first();
            $refund->refresh();

            if ($status === 'succeeded' && $refund->state !== 'done') {
                $refund->update(['state' => 'done', 'reference' => $reference ?? $refund->reference, 'refunded_at' => now(), 'problem' => null]);
                Tell::owners($refund->tenant, 'refunded', $refund->invoice, $refund->money()->format());
            } elseif (in_array($status, ['failed', 'canceled'], true) && $refund->state !== 'failed') {
                // Banks can send it back even after it was called done.
                $refund->update(['state' => 'failed', 'reference' => $reference ?? $refund->reference, 'problem' => mb_substr((string) $problem, 0, 500), 'refunded_at' => null]);
                $this->count($refund, -1);
            } elseif (in_array($status, ['pending', 'requires_action'], true)) {
                $refund->update(['state' => $refund->state === 'done' ? 'done' : 'asking', 'reference' => $reference ?? $refund->reference]);
            }
        });
    }

    /** @param  array<int, string>  $amounts */
    private function write(PlatformPayment $payment, array $amounts, string $reason, string $operationId, string $state, ?string $reference, bool $strict = true): PlatformRefund
    {
        $payment = $payment->refresh();
        $invoice = $payment->invoice;
        $sum = Money::zero($payment->currency);
        $shares = [];

        if ($payment->method === 'credit') {
            throw new DomainRuleViolation('Credit is not money that can be sent back. Add it to the credit of the company instead.');
        }

        foreach ($invoice->lines()->whereIn('id', array_keys($amounts))->get() as $line) {
            $gross = Money::of($amounts[$line->id], $payment->currency)->rounded();

            if (! $gross->isPositive()) {
                continue;
            }

            if ($gross->isMoreThan($this->left($line, $payment->currency))) {
                throw new DomainRuleViolation("More than was paid for \"{$line->description}\".");
            }

            $all = Money::of(bcadd($line->net, $line->tax, 4), $payment->currency);
            $tax = $gross->share($line->tax, $all->amount());
            $shares[] = ['tenant_id' => $payment->tenant_id, 'line_id' => $line->id, 'net' => $gross->minus($tax)->amount(), 'tax' => $tax->amount()];
            $sum = $sum->plus($gross);
        }

        if (! $sum->isPositive() || ($strict && $invoice->status !== 'paid')) {
            throw new DomainRuleViolation('Enter how much of which line is refunded. The invoice must be paid.');
        }

        if ($sum->isMoreThan($payment->money('applied')->minus($payment->money('refunded')))) {
            throw new DomainRuleViolation('More than is left of this payment.');
        }

        $refund = PlatformRefund::create([
            'tenant_id' => $payment->tenant_id, 'payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'state' => $state, 'currency' => $payment->currency, 'amount' => $sum->amount(), 'reference' => $reference,
            'reason' => $reason, 'recorded_by' => Invoicing::actor(), 'operation_id' => $operationId, 'refunded_at' => $state === 'done' ? now() : null,
        ]);
        $refund->lines()->createMany($shares);
        $this->count($refund, 1);
        $this->audit->record('billing.refunded', "Refund of {$sum} for {$invoice->number}", $refund, [], ['reason' => $reason, 'payment' => $payment->reference], $invoice->tenant);
        $state === 'done' && Tell::owners($invoice->tenant, 'refunded', $invoice, $sum->format());

        return $refund;
    }

    /** Keeps the sums on payment, invoice and lines in step, so nothing is given back twice. */
    private function count(PlatformRefund $refund, int $sign): void
    {
        foreach ($refund->lines()->with('line')->get() as $share) {
            $share->line->update(['refunded_net' => bcadd($share->line->refunded_net, bcmul($share->net, (string) $sign, 4), 4), 'refunded_tax' => bcadd($share->line->refunded_tax, bcmul($share->tax, (string) $sign, 4), 4)]);
        }

        foreach ([$refund->payment()->firstOrFail(), $refund->invoice()->firstOrFail()] as $of) {
            $of->update(['refunded' => bcadd((string) $of->refunded, bcmul($refund->amount, (string) $sign, 4), 4)]);
        }
    }

    private function left(PlatformInvoiceLine $line, string $currency): Money
    {
        return Money::of(bcsub(bcadd($line->net, $line->tax, 4), bcadd($line->refunded_net, $line->refunded_tax, 4), 4), $currency);
    }

    /** @return array<int, string> an amount spread over the lines, from the first on */
    private function spread(PlatformInvoice $invoice, Money $amount): array
    {
        $amounts = [];

        foreach ($invoice->lines()->get() as $line) {
            $part = Money::least($amount, $this->left($line, $invoice->currency));

            if ($part->isPositive()) {
                $amounts[$line->id] = $part->amount();
                $amount = $amount->minus($part);
            }
        }

        return $amounts;
    }
}
