<?php

namespace App\Modules\Billing;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformInvoiceLine;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Models\TenantAddon;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * What a company, or an admin for it, can do with its subscription: change the plan, buy add-ons, stop. Everything
 * that costs money becomes an invoice.
 *
 * @phpstan-import-type Line from Invoicing
 */
class CompanyBilling
{
    /** Days that an unpaid change of plan stays open. It is worked out for the day it was asked for. */
    public const CHANGE_DAYS = 3;

    public function __construct(
        private readonly SubscriptionManager $subscriptions,
        private readonly Invoicing $invoicing,
        private readonly TenantAddons $addons,
        private readonly PlatformSettings $settings,
    ) {}

    /** The invoice for the first period of a company that starts without a trial. */
    public function first(Tenant $tenant): ?PlatformInvoice
    {
        $s = $this->subscription($tenant);

        return $s->status !== SubscriptionStatus::Active || $s->price()->isZero() ? null : $this->invoicing->issue($tenant, 'renewal', $s->currency, [[
            ...$this->planLine($s->plan, $s->billing_interval, $s->price()), 'period_start' => $s->current_period_start, 'period_end' => $s->current_period_end, 'effect' => 'start_subscription', 'effect_key' => "first:{$s->id}",
        ]], now()->addDays((int) $this->settings->get('payment_terms_days')));
    }

    /** Invoices what ends within the days set for it. Nothing happens if that was done before. */
    public function due(Tenant $tenant): ?PlatformInvoice
    {
        $s = $this->subscription($tenant);

        if (! $s->status->givesAccess()) {
            return null;
        }

        $until = now()->addDays((int) $this->settings->get('invoice_days_before'));
        $addons = TenantAddon::query()->with('addon')->where('tenant_id', $tenant->id)->where('status', 'active')->where('auto_renew', true)->where('period_end', '<=', $until)->orderBy('id')->get();

        return $this->renewal($tenant, ! $s->cancel_at_period_end && $s->current_period_end->lessThanOrEqualTo($until), $s->cancel_at_period_end ? [] : $addons);
    }

    /**
     * The invoice for the next period and for add-ons that end by then, or the one that is there already.
     *
     * @param  iterable<TenantAddon>  $addons
     */
    public function renewal(Tenant $tenant, bool $withPlan, iterable $addons = []): ?PlatformInvoice
    {
        return DB::transaction(function () use ($tenant, $withPlan, $addons) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $s = $this->subscription($tenant);
            $lines = $due = [];

            if ($withPlan && $s->nextPrice()->isPositive()) {
                $key = "subscription:{$s->id}:{$s->current_period_end->timestamp}";

                if ($known = $this->byKey($tenant, $key)) {
                    return $known;
                }

                // The time that an unpaid change was worked out for is nearly over.
                $this->voidOpen($tenant, ['change'], 'The period is ending');
                $from = $s->status->givesAccess() ? $s->current_period_end : now();
                $due[] = $s->status->givesAccess() ? $s->current_period_end : now();
                $lines[] = [...$this->planLine($s->next_plan_id === null ? $s->plan : $s->nextPlan, $s->nextInterval(), $s->nextPrice()), 'period_start' => $from, 'period_end' => $s->nextInterval()->advance($from), 'effect' => 'renew_subscription', 'effect_key' => $key];
            }

            foreach ($addons as $held) {
                $key = "addon:{$held->id}:{$held->period_end->timestamp}";
                $price = $held->price();

                if ($price === null || ! $price->isPositive() || $held->currency !== $s->currency || $this->byKey($tenant, $key)) {
                    continue;
                }

                $due[] = $held->period_end;
                $lines[] = [...$this->addonLine($held), 'period_start' => $held->period_end, 'period_end' => BillingInterval::from((string) $held->price_type)->advance($held->period_end), 'effect' => 'renew_addon', 'effect_key' => $key];
            }

            return $lines === [] ? null : $this->invoicing->issue($tenant, 'renewal', $s->currency, $lines, max(min($due), now()));
        });
    }

    /**
     * What a change of plan would cost, or when it would happen.
     *
     * @return array{when: 'now'|'free'|'period_end', lines: list<Line>, net: Money}
     */
    public function quote(Tenant $tenant, Plan $plan, BillingInterval $interval, Money $price): array
    {
        $s = $this->subscription($tenant);
        $none = Money::zero($s->currency);

        if ($s->plan_id === $plan->id && $s->billing_interval === $interval && $price->equals($s->price())) {
            throw new DomainRuleViolation('That is the plan the company has now.');
        }

        // Nothing has been paid for the time that is running, so nothing has to be settled.
        if ($s->status !== SubscriptionStatus::Active || $s->current_period_end->isPast() || $s->price()->isZero()) {
            return ['when' => 'free', 'lines' => [], 'net' => $none];
        }

        if ($price->currency !== $s->currency) {
            throw new DomainRuleViolation("The running period was paid in {$s->currency}. Change the currency when it is over.");
        }

        $paid = $this->paidFor($tenant, $s);
        $whole = (int) $s->current_period_start->diffInSeconds($s->current_period_end);
        $left = max(0, (int) now()->diffInSeconds($s->current_period_end));
        // Renewed early, the rest of the period before counts as well, unless that was a free trial.
        $left = $left > $whole && ! PlatformInvoiceLine::query()->where('tenant_id', $tenant->id)->where('kind', 'plan')->where('period_end', $s->current_period_start)->exists() ? $whole : $left;
        $restart = $interval !== $s->billing_interval;
        $unused = $paid->share($left, max(1, $whole));
        $new = $restart ? $price->rounded() : $price->share($left, max(1, $whole));
        $until = $restart ? $interval->advance(now()) : $s->current_period_end;
        $lines = [
            ['kind' => 'unused', 'income' => 'recurring', 'plan_id' => $s->plan_id, 'description' => "{$s->plan->name}, unused time", 'amount' => $unused->negated(), 'period_start' => now(), 'period_end' => $s->current_period_end],
            ['kind' => 'plan', 'income' => 'recurring', 'plan_id' => $plan->id, 'description' => "{$plan->name}, ".strtolower($interval->label()).($restart ? '' : ', remaining time'), 'amount' => $new, 'period_start' => now(), 'period_end' => $until, 'effect' => 'change_plan', 'effect_data' => ['interval' => $interval->value, 'amount' => $price->amount(), 'restart' => $restart]],
        ];
        $lines = array_values(array_filter($lines, fn (array $l) => ! $l['amount']->isZero() || isset($l['effect'])));

        return ['when' => $new->isMoreThan($unused) ? 'now' : 'period_end', 'lines' => $lines, 'net' => $new->minus($unused)];
    }

    /** By the company itself. What costs more is paid first; what costs less begins with the next period. */
    public function change(Tenant $tenant, Plan $plan, BillingInterval $interval, Money $price): ?PlatformInvoice
    {
        return DB::transaction(function () use ($tenant, $plan, $interval, $price) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $s = $this->subscription($tenant);
            $s->status->givesAccess() || throw new DomainRuleViolation('The subscription has ended. Pay the open invoice, or contact us.');
            $quote = $this->quote($tenant, $plan, $interval, $price);
            $this->withdraw($tenant, 'The plan was changed');

            if ($quote['when'] === 'free') {
                $this->subscriptions->changePlan($s, $plan, $interval, $price);

                return $this->due($tenant);
            }

            if ($quote['when'] === 'period_end') {
                $this->subscriptions->changeNext($s, $plan, $interval, $price);

                return null;
            }

            return $this->invoicing->issue($tenant, 'change', $s->currency, $quote['lines'], now()->addDays(self::CHANGE_DAYS));
        });
    }

    /** By an admin: at once. The difference is invoiced or becomes credit, unless the admin settles it in another way. */
    public function changeNow(Tenant $tenant, Plan $plan, BillingInterval $interval, Money $price, bool $charge, ?string $note): ?PlatformInvoice
    {
        return DB::transaction(function () use ($tenant, $plan, $interval, $price, $charge, $note) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $s = $this->subscription($tenant);
            $quote = $charge ? $this->quote($tenant, $plan, $interval, $price) : null;
            $this->withdraw($tenant, 'The plan was changed');
            $charged = $quote !== null && $quote['when'] !== 'free';
            $s = $this->subscriptions->changePlan($s, $plan, $interval, $price, $note, $charged && $interval !== $s->billing_interval);

            if (! $charged) {
                return $this->due($tenant);
            }

            $lines = array_map(fn (array $l) => [...array_diff_key($l, ['effect' => 1, 'effect_data' => 1]), ...($l['kind'] === 'plan' ? ['period_end' => $s->current_period_end] : [])], $quote['lines']);

            return $this->invoicing->issue($tenant, 'change', $s->currency, $lines, now()->addDays((int) $this->settings->get('payment_terms_days')), $note);
        });
    }

    public function cancel(Tenant $tenant, bool $immediately, ?string $note = null): void
    {
        DB::transaction(function () use ($tenant, $immediately, $note) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $this->subscriptions->cancel($this->subscription($tenant), $immediately, $note);
            $this->withdraw($tenant, 'The subscription was cancelled');
        });
    }

    /** An order of the company. It starts when its invoice is paid. */
    public function buy(Tenant $tenant, Addon $addon, ?string $priceType, int $quantity): TenantAddon
    {
        return DB::transaction(function () use ($tenant, $addon, $priceType, $quantity) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $s = $this->subscription($tenant);

            if (! $s->status->givesAccess()) {
                throw new DomainRuleViolation('The subscription has ended, so nothing can be added to it.');
            }

            if ($addon->price('usage', $s->currency) !== null && ($s->status === SubscriptionStatus::Trialing || app(UsageMeter::class)->isBehind($tenant))) {
                throw new DomainRuleViolation('Paying per use is possible once the trial is over and no invoice is overdue.');
            }

            $held = $this->addons->order($tenant, $addon, $priceType, $quantity, $s->currency, Invoicing::actor());

            if ($held->status === 'pending') {
                $this->invoicing->issue($tenant, 'order', $s->currency, [[...$this->addonLine($held), 'effect' => 'start_addon', 'effect_key' => "order:{$held->id}"]], now()->addDays((int) $this->settings->get('payment_terms_days')));
            }

            return $held->refresh();
        });
    }

    /** An admin records money that did not come through a gateway. */
    public function record(PlatformInvoice $invoice, string $method, string $reference, ?Money $amount = null, ?\DateTimeInterface $on = null): void
    {
        DB::transaction(function () use ($invoice, $method, $reference, $amount, $on) {
            Tenant::query()->whereKey($invoice->tenant_id)->lockForUpdate()->first();
            $invoice->refresh();

            if (! $invoice->isOpen()) {
                throw new DomainRuleViolation("Invoice {$invoice->number} is not open any more. Load the page to see what happened.");
            }

            $key = mb_substr("{$method}:{$invoice->id}:".mb_strtolower(trim($reference)), 0, 191);

            if (Models\PlatformPayment::query()->where('operation_key', $key)->exists()) {
                throw new DomainRuleViolation('A payment with this reference is recorded for this invoice already.');
            }

            $this->invoicing->receive($invoice, $method, $key, $amount ?? $invoice->due(), $reference, $on ? now()->setDateTimeFrom($on) : null);
        });
    }

    /** The next period is paid, outside of any gateway. The invoice is written if there is none yet. */
    public function renewPaid(Tenant $tenant, string $expectedPeriodEnd, string $method, string $reference): void
    {
        DB::transaction(function () use ($tenant, $expectedPeriodEnd, $method, $reference) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $s = $this->subscription($tenant);

            if ($s->current_period_end->toIso8601String() !== $expectedPeriodEnd) {
                throw new DomainRuleViolation('The subscription has changed in the meantime. Check the current period and try again.');
            }

            if ($s->nextPrice()->isZero()) {
                $this->subscriptions->renew($s, $expectedPeriodEnd, $reference);

                return;
            }

            $first = PlatformInvoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->whereHas('lines', fn ($q) => $q->where('effect', 'start_subscription'))->first();
            $invoice = $first && ! $s->status->givesAccess() ? $first : $this->renewal($tenant, true);

            if ($first && $s->status->givesAccess()) {
                throw new DomainRuleViolation("Invoice {$first->number} for the running period is not paid yet. That comes first.");
            }

            // Credit may have covered all of it.
            if ($invoice?->isOpen()) {
                $this->record($invoice, $method, $reference);
            }
        });
    }

    /** What the company paid for the running period, after discounts and refunds. Before there were invoices, that was the full price. */
    private function paidFor(Tenant $tenant, Subscription $s): Money
    {
        $lines = PlatformInvoiceLine::query()->with('invoice.lines')->where('tenant_id', $tenant->id)->whereIn('kind', ['plan', 'unused'])->where('period_end', $s->current_period_end)
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'void')->where('currency', $s->currency))->get()
            // A change that is asked for, but not paid, has not happened.
            ->reject(fn (PlatformInvoiceLine $l) => $l->invoice->isOpen() && $l->invoice->kind === 'change' && $l->invoice->lines->contains('effect', 'change_plan'));

        if ($lines->isEmpty()) {
            return $s->price();
        }

        if ($open = $lines->first(fn (PlatformInvoiceLine $l) => $l->invoice->isOpen())) {
            throw new DomainRuleViolation("Invoice {$open->invoice->number} for the running period is not paid yet. That comes first.");
        }

        // After a change, the lines cover the rest of the period only. The price agreed then is what counts for it.
        if ($lines->contains(fn (PlatformInvoiceLine $l) => $l->kind === 'unused' || $l->invoice->kind === 'change')) {
            $last = $lines->where('kind', 'plan')->sortByDesc('id')->first();
            $part = bccomp($last->amount, '0', 4) > 0 ? bcdiv(bcsub($last->net, $last->refunded_net, 4), $last->amount, 12) : '1';

            return $s->price()->times($part)->rounded();
        }

        return Money::of($lines->reduce(fn (string $sum, PlatformInvoiceLine $l) => bcadd($sum, bcsub($l->net, $l->refunded_net, 4), 4), '0'), $s->currency);
    }

    /** Takes back invoices for a future that will be different now. They are written again when their time comes. */
    private function withdraw(Tenant $tenant, string $reason): void
    {
        $this->voidOpen($tenant, ['change'], $reason);
        PlatformInvoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->where('kind', 'renewal')
            ->whereHas('lines', fn ($q) => $q->where('effect', 'renew_subscription'))->get()->each(fn (PlatformInvoice $i) => $this->invoicing->void($i, $reason));
    }

    /** @param  list<string>  $kinds */
    private function voidOpen(Tenant $tenant, array $kinds, string $reason): void
    {
        PlatformInvoice::query()->where('tenant_id', $tenant->id)->where('status', 'open')->whereIn('kind', $kinds)
            // What an admin changed at once is owed; only an order that has not happened yet can be dropped.
            ->whereHas('lines', fn ($q) => $q->whereNotNull('effect'))->get()->each(fn (PlatformInvoice $i) => $this->invoicing->void($i, $reason));
    }

    private function byKey(Tenant $tenant, string $key): ?PlatformInvoice
    {
        return PlatformInvoiceLine::query()->with('invoice')->where('tenant_id', $tenant->id)->where('effect_key', $key)->first()?->invoice;
    }

    /** @return Line */
    private function planLine(Plan $plan, BillingInterval $interval, Money $price): array
    {
        return ['kind' => 'plan', 'income' => 'recurring', 'plan_id' => $plan->id, 'description' => "{$plan->name}, ".strtolower($interval->label()), 'amount' => $price->rounded()];
    }

    /** @return Line */
    private function addonLine(TenantAddon $held): array
    {
        $amount = $held->price() ?? Money::zero((string) $held->currency);

        return ['kind' => 'addon', 'income' => $held->isRecurring() ? 'recurring' : 'one_time', 'addon_id' => $held->addon_id, 'tenant_addon_id' => $held->id, 'quantity' => $held->quantity, 'unit_price' => (string) $held->amount,
            'description' => $held->addon->name.($held->isRecurring() ? ', '.$held->price_type : ''), 'amount' => $amount->rounded()];
    }

    private function subscription(Tenant $tenant): Subscription
    {
        return Subscription::query()->with(['plan', 'nextPlan'])->where('tenant_id', $tenant->id)->first() ?? throw new DomainRuleViolation('This company has no subscription yet.');
    }
}
