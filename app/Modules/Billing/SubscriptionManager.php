<?php

namespace App\Modules\Billing;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Models\SubscriptionEvent;
use App\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Every change to a subscription. Each method locks the row, checks the current
 * state, and writes both a subscription event and an audit entry.
 */
class SubscriptionManager
{
    private const NOTHING_NEXT = ['next_plan_id' => null, 'next_interval' => null, 'next_amount' => null];

    public function __construct(private readonly AuditLogger $audit) {}

    public function start(Tenant $tenant, Plan $plan, BillingInterval $interval, Money $price, bool $trial): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan, $interval, $price, $trial) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

            if ($tenant->subscription()->exists()) {
                throw new DomainRuleViolation('This company already has a subscription.');
            }

            $this->assertPrice($price);
            $now = now();
            $trial = $trial && $plan->trial_days > 0;
            $trialEnds = $trial ? $now->copy()->addDays($plan->trial_days) : null;

            $subscription = Subscription::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => $trial ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
                'billing_interval' => $interval,
                'currency' => $price->currency,
                'amount' => $price->amount(),
                'trial_ends_at' => $trialEnds,
                'current_period_start' => $now,
                'current_period_end' => $trialEnds ?? $interval->advance($now),
            ]);

            $this->log($subscription, $trial ? 'trial_started' : 'started', null);

            return $subscription;
        });
    }

    /** Takes effect now. The current period stays, unless a new one is to begin today. What it costs is a matter of the invoice. */
    public function changePlan(Subscription $subscription, Plan $plan, BillingInterval $interval, Money $price, ?string $note = null, bool $restart = false): Subscription
    {
        return $this->change($subscription, 'plan_changed', function (Subscription $s) use ($plan, $interval, $price, $restart) {
            $this->assertPrice($price);
            $s->fill([
                'plan_id' => $plan->id,
                'billing_interval' => $interval,
                'currency' => $price->currency,
                'amount' => $price->amount(),
                ...self::NOTHING_NEXT,
                ...($restart ? ['current_period_start' => now(), 'current_period_end' => $interval->advance(now()), 'last_reminder' => null] : []),
            ])->unsetRelation('plan');
        }, note: $note);
    }

    /** From the next period on. */
    public function changeNext(Subscription $subscription, Plan $plan, BillingInterval $interval, Money $price): Subscription
    {
        return $this->change($subscription, 'change_scheduled', function (Subscription $s) use ($plan, $interval, $price) {
            $this->assertPrice($price);

            if (! $s->status->givesAccess() || $price->currency !== $s->currency) {
                throw new DomainRuleViolation('This subscription cannot be changed in this way.');
            }

            $s->fill(['next_plan_id' => $plan->id, 'next_interval' => $interval->value, 'next_amount' => $price->amount(), 'cancel_at_period_end' => false]);
        }, note: "To {$plan->name}, {$price} per {$interval->per()}, from the next period");
    }

    public function keepPlan(Subscription $subscription): Subscription
    {
        return $this->change($subscription, 'change_withdrawn', function (Subscription $s) {
            $s->next_plan_id !== null || throw new DomainRuleViolation('No change is planned.');
            $s->fill(self::NOTHING_NEXT);
        });
    }

    /**
     * Records one paid period.
     *
     * $expectedPeriodEnd is the period end the admin saw on screen. If it no
     * longer matches, the renewal was already recorded (double click, second tab,
     * colleague) and is refused.
     */
    public function renew(Subscription $subscription, string $expectedPeriodEnd, string $reference, ?string $note = null): Subscription
    {
        return $this->change($subscription, 'renewed', function (Subscription $s) use ($expectedPeriodEnd) {
            if ($s->current_period_end->toIso8601String() !== $expectedPeriodEnd) {
                throw new DomainRuleViolation('This subscription changed since you opened the page. Check the history before renewing again.');
            }

            $this->advancePeriod($s);
        }, $reference, $note);
    }

    /** One more period, because an invoice for it was paid. */
    public function extend(Subscription $subscription, string $reference): Subscription
    {
        return $this->change($subscription, 'renewed', $this->advancePeriod(...), $reference);
    }

    /** The first period was never paid. */
    public function endUnpaid(Subscription $subscription, string $reference): Subscription
    {
        return $this->change($subscription, 'expired', fn (Subscription $s) => $this->end($s, SubscriptionStatus::Expired, now()), $reference);
    }

    private function advancePeriod(Subscription $s): void
    {
        // Trials, paid-up and grace periods continue without a gap; a lapsed one restarts today.
        $start = $s->status->givesAccess() ? $s->current_period_end : now();

        if ($s->next_plan_id !== null) {
            $s->fill(['plan_id' => $s->next_plan_id, 'billing_interval' => $s->next_interval, 'amount' => $s->next_amount, ...self::NOTHING_NEXT])->unsetRelation('plan');
        }

        $s->fill([
            'status' => SubscriptionStatus::Active,
            'trial_ends_at' => null,
            'current_period_start' => $start,
            'current_period_end' => $s->billing_interval->advance($start),
            'grace_ends_at' => null,
            'ended_at' => null,
            'cancel_at_period_end' => false,
            'last_reminder' => null,
        ]);
    }

    public function extendTrial(Subscription $subscription, int $days, ?string $note = null): Subscription
    {
        return $this->change($subscription, 'trial_extended', function (Subscription $s) use ($days) {
            if ($s->status !== SubscriptionStatus::Trialing) {
                throw new DomainRuleViolation('Only a running trial can be extended.');
            }

            $end = $s->trial_ends_at->copy()->addDays($days);
            $s->fill(['trial_ends_at' => $end, 'current_period_end' => $end, 'last_reminder' => null]);
        }, note: $note);
    }

    public function cancel(Subscription $subscription, bool $immediately, ?string $note = null): Subscription
    {
        return $this->change($subscription, $immediately ? 'cancelled' : 'cancellation_scheduled', function (Subscription $s) use ($immediately) {
            if (! $s->status->givesAccess()) {
                throw new DomainRuleViolation('This subscription has already ended.');
            }

            if ($immediately) {
                $this->end($s, SubscriptionStatus::Cancelled, now());
            } elseif ($s->status === SubscriptionStatus::Grace) {
                throw new DomainRuleViolation('The paid period is already over. Cancel now instead.');
            } else {
                $s->cancel_at_period_end = true;
            }
        }, note: $note);
    }

    public function keep(Subscription $subscription): Subscription
    {
        return $this->change($subscription, 'cancellation_withdrawn', function (Subscription $s) {
            if (! $s->cancel_at_period_end || ! $s->status->givesAccess()) {
                throw new DomainRuleViolation('No cancellation is scheduled.');
            }

            $s->cancel_at_period_end = false;
        });
    }

    /**
     * Applies whatever is due by $now and returns true if the status changed.
     * Safe to run repeatedly and after an outage: it catches up step by step.
     */
    public function advance(Subscription $subscription, Carbon $now): bool
    {
        $changed = false;

        while ($event = $this->dueEvent($subscription->refresh(), $now)) {
            $subscription = $this->change($subscription, $event, function (Subscription $s) use ($event, $now) {
                if ($this->dueEvent($s, $now) !== $event) {
                    throw new DomainRuleViolation('Already advanced.');
                }

                $deadline = $s->deadline();

                match ($event) {
                    'cancelled' => $this->end($s, SubscriptionStatus::Cancelled, $deadline),
                    'expired' => $this->end($s, SubscriptionStatus::Expired, $deadline),
                    'grace_started' => $s->fill([
                        'status' => SubscriptionStatus::Grace,
                        'grace_ends_at' => $deadline->copy()->addDays($s->plan->grace_days),
                        'last_reminder' => null,
                    ]),
                    'rolled_over' => $this->advancePeriod($s),
                    default => throw new LogicException("Unknown event [{$event}]."),
                };
            });
            $changed = true;
        }

        return $changed;
    }

    private function dueEvent(Subscription $s, Carbon $now): ?string
    {
        $deadline = $s->deadline();

        if ($deadline === null || $deadline->greaterThan($now)) {
            return null;
        }

        return match (true) {
            $s->status === SubscriptionStatus::Grace => 'expired',
            $s->cancel_at_period_end => 'cancelled',
            $s->status === SubscriptionStatus::Active && $s->nextPrice()->isZero() => 'rolled_over', // free plans have nothing to renew
            $s->plan->grace_days > 0 && ! $s->nextPrice()->isZero() => 'grace_started',
            default => 'expired',
        };
    }

    private function end(Subscription $s, SubscriptionStatus $status, Carbon $at): void
    {
        $s->fill(['status' => $status, 'ended_at' => $at, 'grace_ends_at' => null, 'cancel_at_period_end' => false, ...self::NOTHING_NEXT]);
    }

    private function change(Subscription $subscription, string $event, Closure $mutate, ?string $reference = null, ?string $note = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $event, $mutate, $reference, $note) {
            /** @var Subscription $locked */
            $locked = Subscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $mutate($locked);
            $locked->save();
            $this->log($locked, $event, $from, $reference, $note);

            return $locked;
        });
    }

    private function log(Subscription $s, string $event, ?SubscriptionStatus $from, ?string $reference = null, ?string $note = null): void
    {
        $s->load(['plan', 'tenant']);

        SubscriptionEvent::create([
            'tenant_id' => $s->tenant_id,
            'subscription_id' => $s->id,
            'event' => $event,
            'from_status' => $from,
            'to_status' => $s->status,
            'plan_id' => $s->plan_id,
            'billing_interval' => $s->billing_interval->value,
            'currency' => $s->currency,
            'amount' => $s->amount,
            'period_end' => $s->current_period_end,
            'reference' => $reference,
            'note' => $note,
            'actor_name' => Auth::guard('platform')->user()->name ?? 'System',
        ]);

        $this->audit->record(
            "subscription.{$event}",
            'Subscription '.str_replace('_', ' ', $event)." ({$s->plan->name}, {$s->billing_interval->value}, {$s->price()})",
            $s,
            ['status' => $from?->value],
            ['status' => $s->status->value, 'period_end' => $s->current_period_end->toIso8601String(), 'reference' => $reference],
            $s->tenant,
        );
    }

    private function assertPrice(Money $price): void
    {
        if ($price->isNegative()) {
            throw new DomainRuleViolation('A subscription price cannot be negative.');
        }
    }
}
