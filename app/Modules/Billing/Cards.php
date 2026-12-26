<?php

namespace App\Modules\Billing;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Gateways\Declined;
use App\Modules\Billing\Gateways\Stripe;
use App\Modules\Billing\Gateways\Unreachable;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\PaymentAttempt;
use App\Modules\Billing\Models\PaymentGateway;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformPayment;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Payments by card. The gateway is asked outside of any transaction, and what we are about to ask is saved first.
 * Webhook, return page and our own question can all report the same payment: Invoicing::receive posts it once.
 */
class Cards
{
    public function __construct(
        private readonly Stripe $stripe,
        private readonly Invoicing $invoicing,
        private readonly Refunds $refunds,
        private readonly PlatformSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return string the address of the page on which the invoice is paid */
    public function page(PlatformInvoice $invoice, bool $keepCard, string $back): string
    {
        if (! $invoice->isOpen() || ! Stripe::isOpen($invoice->currency)) {
            throw new DomainRuleViolation('This invoice cannot be paid by card.');
        }

        try {
            $session = $this->stripe->checkout($this->customer($invoice->tenant), $invoice->due(), "Invoice {$invoice->number}", $invoice->ulid, $keepCard, "{$back}?paid={CHECKOUT_SESSION_ID}", $back);
        } catch (Declined|Unreachable $e) {
            report($e);
            throw new DomainRuleViolation('The payment page cannot be opened at the moment. Try again later, or pay by bank transfer.');
        }

        return (string) $session['url'];
    }

    /** The payer is back from the page. The webhook may have been faster, or may come later. */
    public function returned(PlatformInvoice $invoice, string $sessionId): bool
    {
        try {
            $session = $this->stripe->session($sessionId);

            if (($session['client_reference_id'] ?? null) !== $invoice->ulid || ($session['payment_status'] ?? null) !== 'paid' || ! is_string($session['payment_intent'] ?? null)) {
                return false;
            }

            return $this->take($this->stripe->intent($session['payment_intent'])) !== null;
        } catch (Declined|Unreachable) {
            return false; // The webhook brings it.
        }
    }

    /** Charges the saved card for an invoice that is due. */
    public function charge(PlatformInvoice $invoice): void
    {
        $profile = BillingProfile::of($invoice->tenant_id);
        $attempt = DB::transaction(function () use ($invoice, $profile) {
            Tenant::query()->whereKey($invoice->tenant_id)->lockForUpdate()->first();
            $invoice->refresh();

            if (! $invoice->isOpen() || $profile->card_ref === null || ! Stripe::isOpen($invoice->currency)) {
                return null;
            }

            $open = $invoice->attemptLog()->whereIn('state', ['asking', 'unsure'])->first();

            return $open ?? PaymentAttempt::create(['tenant_id' => $invoice->tenant_id, 'invoice_id' => $invoice->id, 'number' => $invoice->attemptLog()->count() + 1, 'state' => 'asking', 'amount' => $invoice->due()->amount(), 'card_ref' => $profile->card_ref]);
        });

        if ($attempt === null) {
            return;
        }

        try {
            // We asked before and did not hear the answer: first see whether it happened.
            $intent = $attempt->wasRecentlyCreated ? null : $this->stripe->intentOf((string) $profile->customer_ref, "a{$attempt->id}");

            if ($intent === null && ! $attempt->wasRecentlyCreated && (bccomp($attempt->amount, $invoice->due()->amount(), 4) !== 0 || $attempt->card_ref !== $profile->card_ref)) {
                $attempt->update(['state' => 'failed', 'message' => 'Not carried out. The amount or the card has changed since.']);
                $this->charge($invoice);

                return;
            }

            $intent ??= $this->stripe->charge((string) $profile->customer_ref, $attempt->card_ref, $invoice->due(), "Invoice {$invoice->number}", $invoice->ulid, "a{$attempt->id}");
        } catch (Unreachable $e) {
            $attempt->update(['state' => 'unsure', 'message' => mb_substr($e->getMessage(), 0, 500)]);
            $invoice->update(['next_attempt_at' => now()->addHour()]);

            return;
        } catch (Declined $e) {
            $this->declined($invoice, $attempt, $e->getMessage());

            return;
        }

        match ($intent['status'] ?? null) {
            'succeeded' => $this->take([...$intent, 'metadata' => ['invoice' => $invoice->ulid, 'attempt' => "a{$attempt->id}"]]),
            'processing' => $attempt->update(['state' => 'unsure', 'reference' => $intent['id'], 'message' => 'Being processed by the bank.']) && $invoice->update(['next_attempt_at' => now()->addHours(6)]),
            default => $this->declined($invoice, $attempt, 'The bank wants the owner of the card to confirm this payment.', $intent['id'] ?? null),
        };
    }

    /**
     * Posts a payment that Stripe reports as succeeded.
     *
     * @param  array<string, mixed>  $intent
     */
    public function take(array $intent): ?PlatformPayment
    {
        $invoice = PlatformInvoice::query()->where('ulid', (string) data_get($intent, 'metadata.invoice'))->first();

        if (! $invoice || ($intent['status'] ?? null) !== 'succeeded') {
            return null;
        }

        $card = data_get($intent, 'payment_method.card');
        $payment = $this->invoicing->receive($invoice, 'stripe', "stripe:{$intent['id']}", Stripe::money((int) ($intent['amount_received'] ?? $intent['amount']), (string) $intent['currency']), (string) $intent['id'],
            details: $card ? ucfirst((string) $card['brand'])." {$card['last4']}" : null);

        if (preg_match('/^a(\d+)$/', (string) data_get($intent, 'metadata.attempt'), $m)) {
            PaymentAttempt::query()->where('tenant_id', $invoice->tenant_id)->whereKey((int) $m[1])->update(['state' => 'paid', 'reference' => $intent['id'], 'message' => null]);
        }

        if ($card && ($intent['setup_future_usage'] ?? null) === 'off_session' && $payment->wasRecentlyCreated) {
            $profile = BillingProfile::of($invoice->tenant_id);
            $profile->fill(['gateway' => 'stripe', 'customer_ref' => $intent['customer'], 'card_ref' => data_get($intent, 'payment_method.id'), 'card_brand' => $card['brand'], 'card_last4' => $card['last4'], 'card_expires' => sprintf('%02d/%d', $card['exp_month'], $card['exp_year'])])->save();
            $this->audit->record('billing.card_saved', "Saved the card ending in {$card['last4']}", $profile, tenant: $invoice->tenant);
        }

        return $payment;
    }

    public function forget(BillingProfile $profile): void
    {
        $card = $profile->card_ref ?? throw new DomainRuleViolation('No card is saved.');
        $last = $profile->card_last4;
        $profile->update(['card_ref' => null, 'card_brand' => null, 'card_last4' => null, 'card_expires' => null]);
        $this->audit->record('billing.card_removed', "Removed the card ending in {$last}", $profile, tenant: $profile->tenant);

        try {
            $this->stripe->forget($card);
        } catch (Declined|Unreachable $e) {
            report($e); // We no longer use it either way.
        }
    }

    /**
     * A message of Stripe, whose signature is checked already.
     *
     * @param  array<string, mixed>  $message
     */
    public function hear(array $message): string
    {
        $object = (array) data_get($message, 'data.object');
        $id = (string) ($object['id'] ?? '');

        return match ($message['type'] ?? null) {
            // Asked for again, because messages can be late and out of order.
            'payment_intent.succeeded' => $this->take($this->stripe->intent($id)) ? 'Payment posted' : 'Not a payment of ours',
            'payment_intent.payment_failed' => $this->failed($object),
            'refund.created', 'refund.updated', 'refund.failed' => $this->refunds->reported($object),
            default => 'Not needed',
        };
    }

    /** @param  array<string, mixed>  $intent */
    private function failed(array $intent): string
    {
        $attempt = preg_match('/^a(\d+)$/', (string) data_get($intent, 'metadata.attempt'), $m) ? PaymentAttempt::query()->whereKey((int) $m[1])->whereIn('state', ['asking', 'unsure'])->first() : null;
        $invoice = $attempt ? PlatformInvoice::query()->find($attempt->invoice_id) : null;

        // Our own question gets the same answer at the same time. Only an attempt that waits for the bank needs this one.
        if (! $attempt || ! $invoice || $attempt->state !== 'unsure') {
            return 'Known already';
        }

        $this->declined($invoice, $attempt, (string) (data_get($intent, 'last_payment_error.message') ?? 'The bank declined the payment.'), (string) $intent['id']);

        return 'Attempt failed';
    }

    private function declined(PlatformInvoice $invoice, PaymentAttempt $attempt, string $words, ?string $reference = null): void
    {
        $attempt->update(['state' => 'failed', 'reference' => $reference, 'message' => mb_substr($words, 0, 500)]);
        $tries = $invoice->attempts + 1;
        $wait = array_values((array) $this->settings->get('card_retry_days'))[$tries - 1] ?? null;
        $invoice->update(['attempts' => $tries, 'next_attempt_at' => $wait === null ? null : now()->addDays((int) $wait)]);
        $this->audit->record('billing.card_declined', "The card was not accepted for {$invoice->number}", $invoice, [], ['reason' => $attempt->message, 'attempt' => $attempt->number], $invoice->tenant);
        Tell::owners($invoice->tenant, 'declined', $invoice, $attempt->message);
    }

    private function customer(Tenant $tenant): string
    {
        $profile = BillingProfile::of($tenant->id);

        if ($profile->customer_ref === null) {
            $customer = $this->stripe->customer($profile->name ?? $tenant->name, $profile->email ?? $tenant->email, $tenant->ulid);
            $profile->fill(['gateway' => 'stripe', 'customer_ref' => (string) $customer['id']])->save();
        }

        return (string) $profile->customer_ref;
    }

    /** @param  array{secret_key: string, webhook_secret: string}  $credentials */
    public function connect(array $credentials): PaymentGateway
    {
        $gateway = Stripe::account() ?? new PaymentGateway(['gateway' => 'stripe']);
        $gateway->credentials = $credentials;

        try {
            $account = $this->stripe->check($gateway);
        } catch (Declined|Unreachable $e) {
            throw new DomainRuleViolation('It does not work yet: '.$e->getMessage());
        }

        $changed = $gateway->exists && $gateway->account_name !== $account['name'];
        $gateway->fill(['account_name' => $account['name'], 'is_test' => $account['test'], 'checked_at' => now(), 'is_active' => true, 'error' => null])->save();

        // Customers and cards belong to one account. In another one they do not exist.
        if ($changed) {
            BillingProfile::query()->whereNotNull('customer_ref')->update(['customer_ref' => null, 'card_ref' => null, 'card_brand' => null, 'card_last4' => null, 'card_expires' => null]);
        }

        $this->audit->record('settings.gateway_connected', "Connected Stripe: {$account['name']}", $gateway, [], ['test' => $account['test']]);

        return $gateway;
    }
}
