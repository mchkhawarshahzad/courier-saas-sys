<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Notifications\SubscriptionNotice;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class AdvanceSubscriptions extends Command
{
    protected $signature = 'subscriptions:advance';

    protected $description = 'End trials and periods that are due, start grace, expire subscriptions and send reminders';

    public function handle(TenantContext $context, SubscriptionManager $manager): int
    {
        return $context->runAsPlatform(function () use ($manager) {
            $failed = 0;
            $changed = 0;

            Subscription::query()->with(['tenant', 'plan'])
                ->whereHas('tenant', fn ($q) => $q->whereIn('status', [TenantStatus::Active, TenantStatus::Suspended]))
                ->whereIn('status', [SubscriptionStatus::Trialing, SubscriptionStatus::Active, SubscriptionStatus::Grace])
                ->chunkById(200, function ($subscriptions) use ($manager, &$failed, &$changed) {
                    foreach ($subscriptions as $subscription) {
                        // One company's failure must not stop the others.
                        try {
                            if ($manager->advance($subscription, now())) {
                                $changed++;
                                $this->announceChange($subscription->refresh());
                            } else {
                                $this->remind($subscription);
                            }
                        } catch (Throwable $e) {
                            $failed++;
                            report($e);
                        }
                    }
                });

            $this->info("Changed {$changed}, failed {$failed}.");

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        });
    }

    private function announceChange(Subscription $subscription): void
    {
        $kind = match ($subscription->status) {
            SubscriptionStatus::Grace => 'grace',
            SubscriptionStatus::Expired => 'expired',
            SubscriptionStatus::Cancelled => 'cancelled',
            default => null,
        };

        if ($kind) {
            $this->notifyOwners($subscription, $kind);
        }
    }

    private function remind(Subscription $subscription): void
    {
        if ($subscription->status === SubscriptionStatus::Grace || $subscription->price()->isZero()) {
            return;
        }

        $daysLeft = (int) ceil(now()->diffInDays($subscription->deadline()));
        $due = collect(config()->array('platform.renewal_reminder_days'))->filter(fn (int $day) => $daysLeft <= $day)->min();
        $marker = $due === null ? null : $subscription->current_period_end->toDateString().":{$due}";

        if ($marker === null || $subscription->last_reminder === $marker) {
            return;
        }

        // Claim the reminder first, so a second scheduler run cannot send it twice.
        $claimed = Subscription::query()->whereKey($subscription->id)
            ->where(fn ($q) => $q->whereNull('last_reminder')->orWhere('last_reminder', '!=', $marker))
            ->update(['last_reminder' => $marker]);

        if ($claimed) {
            $this->notifyOwners($subscription, 'ending');
        }
    }

    private function notifyOwners(Subscription $subscription, string $kind): void
    {
        $date = ($subscription->deadline() ?? now())->copy()->timezone($subscription->tenant->timezone)->format('j F Y');

        User::query()->where('tenant_id', $subscription->tenant_id)->staff()->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('key', Role::OWNER))->get()
            ->each(fn (User $owner) => $owner->notify(new SubscriptionNotice($kind, $date)));
    }
}
