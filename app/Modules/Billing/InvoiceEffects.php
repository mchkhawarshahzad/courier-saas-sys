<?php

namespace App\Modules\Billing;

use App\Core\Money\Money;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformInvoiceLine;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Models\TenantAddon;
use LogicException;

/** What happens when an invoice is paid, line by line. */
class InvoiceEffects
{
    public function __construct(private readonly SubscriptionManager $subscriptions, private readonly TenantAddons $addons) {}

    public function apply(PlatformInvoice $invoice, PlatformInvoiceLine $line): void
    {
        $period = match ($line->effect) {
            null => null,
            'renew_subscription' => $this->renew($invoice),
            // Access was given before the payment. If it has ended in the meantime, the period begins today.
            'start_subscription' => $this->subscription($invoice)->status->givesAccess() ? null : $this->renew($invoice),
            'change_plan' => $this->change($invoice, $line),
            'start_addon' => $this->start($line),
            'renew_addon' => $this->extend($line),
            default => throw new LogicException("Unknown effect [{$line->effect}]."),
        };

        // Paid late, a period begins later than the invoice said.
        if ($period !== null) {
            $line->update(['period_start' => $period[0], 'period_end' => $period[1]]);
        }
    }

    /** @return array{0: mixed, 1: mixed} */
    private function renew(PlatformInvoice $invoice): array
    {
        $subscription = $this->subscription($invoice);
        $from = $subscription->status->givesAccess() ? $subscription->current_period_end : now();
        $subscription = $this->subscriptions->extend($subscription, $invoice->number);

        return [$from, $subscription->current_period_end];
    }

    /** @return array{0: mixed, 1: mixed} */
    private function change(PlatformInvoice $invoice, PlatformInvoiceLine $line): array
    {
        /** @var array{interval: string, amount: string, restart: bool} $to */
        $to = $line->effect_data;
        $subscription = $this->subscriptions->changePlan($this->subscription($invoice), Plan::query()->findOrFail($line->plan_id), BillingInterval::from($to['interval']), Money::of($to['amount'], $invoice->currency), "Invoice {$invoice->number}", (bool) $to['restart']);

        return [now(), $subscription->current_period_end];
    }

    /** @return array{0: mixed, 1: mixed} */
    private function start(PlatformInvoiceLine $line): array
    {
        $held = $this->addons->start($this->addon($line));

        return [$held->starts_at, $held->period_end];
    }

    /** @return array{0: mixed, 1: mixed} */
    private function extend(PlatformInvoiceLine $line): array
    {
        $held = $this->addon($line);
        $from = $held->status === 'active' ? $held->period_end : now();

        return [$from, $this->addons->extend($held)->period_end];
    }

    private function subscription(PlatformInvoice $invoice): Subscription
    {
        return Subscription::query()->where('tenant_id', $invoice->tenant_id)->firstOrFail();
    }

    private function addon(PlatformInvoiceLine $line): TenantAddon
    {
        return TenantAddon::query()->where('tenant_id', $line->tenant_id)->findOrFail($line->tenant_addon_id);
    }
}
