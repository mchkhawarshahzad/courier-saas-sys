<?php

namespace App\Modules\Platform;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Notifications\CompanyStatusChanged;
use App\Modules\Platform\Notifications\OwnerWelcome;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** The only code that changes a company's status. */
class TenantLifecycle
{
    public function __construct(
        private readonly SubscriptionManager $subscriptions,
        private readonly CompanyBilling $billing,
        private readonly AccountTokens $tokens,
        private readonly AuditLogger $audit,
    ) {}

    public function approve(Tenant $tenant, Plan $plan, BillingInterval $interval, Money $price, bool $trial): Tenant
    {
        return $this->transition($tenant, TenantStatus::Active, null, function (Tenant $tenant) use ($plan, $interval, $price, $trial) {
            $tenant->approved_at = now();
            $this->subscriptions->start($tenant, $plan, $interval, $price, $trial);
            $this->billing->first($tenant);
            $this->owners($tenant)->each(
                fn (User $owner) => $owner->notify(new OwnerWelcome($this->tokens->issue($owner, AccountTokens::INVITE)))
            );
        }, TenantStatus::Pending);
    }

    public function reject(Tenant $tenant, string $reason): Tenant
    {
        return $this->transition($tenant, TenantStatus::Rejected, $reason, fn () => $this->tellOwners($tenant, 'rejected', $reason));
    }

    public function suspend(Tenant $tenant, string $reason): Tenant
    {
        return $this->transition($tenant, TenantStatus::Suspended, $reason, function (Tenant $tenant) use ($reason) {
            $tenant->suspended_at = now();
            $this->tellOwners($tenant, 'suspended', $reason);
        });
    }

    public function reactivate(Tenant $tenant): Tenant
    {
        return $this->transition($tenant, TenantStatus::Active, null, function (Tenant $tenant) {
            $tenant->suspended_at = null;
            $this->tellOwners($tenant, 'reactivated', null);
        }, TenantStatus::Suspended);
    }

    /** Blocks access for good. Data stays until retention removes it. */
    public function terminate(Tenant $tenant, string $reason): Tenant
    {
        return $this->transition($tenant, TenantStatus::Terminated, $reason, function (Tenant $tenant) use ($reason) {
            $tenant->terminated_at = now();
            $subscription = $tenant->subscription()->first();

            if ($subscription?->status->givesAccess()) {
                $this->billing->cancel($tenant, immediately: true, note: 'Company terminated');
            }

            $this->tellOwners($tenant, 'terminated', $reason);
        });
    }

    private function transition(Tenant $tenant, TenantStatus $to, ?string $reason, Closure $effects, ?TenantStatus $from = null): Tenant
    {
        return DB::transaction(function () use ($tenant, $to, $reason, $effects, $from) {
            /** @var Tenant $locked */
            $locked = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $before = $locked->status;

            if (! $before->canBecome($to) || ($from !== null && $before !== $from)) {
                throw new DomainRuleViolation("A company that is {$before->value} cannot become {$to->value} this way.");
            }

            $effects($locked);
            $locked->fill(['status' => $to, 'status_reason' => $reason])->save();
            $this->audit->record("tenant.{$to->value}", "{$locked->name}: {$before->label()} → {$to->label()}", $locked,
                ['status' => $before->value], ['status' => $to->value, 'reason' => $reason], $locked);

            return $locked;
        });
    }

    /** @return Collection<int, User> */
    private function owners(Tenant $tenant): Collection
    {
        return User::query()->where('tenant_id', $tenant->id)->staff()->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('key', Role::OWNER))->get();
    }

    private function tellOwners(Tenant $tenant, string $change, ?string $reason): void
    {
        $this->owners($tenant)->each(fn (User $owner) => $owner->notify(new CompanyStatusChanged($change, $reason)));
    }
}
