<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Exceptions\LimitReached;
use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What a company may use, and how much it uses now. A per-company override
 * beats the plan. Without a subscription nothing is included.
 */
class Entitlements
{
    /** The limit, or null for unlimited. Switches return 0 or 1. */
    public function value(Tenant $tenant, string $feature): ?int
    {
        if (! in_array($feature, FeatureCatalogue::keys(), true)) {
            throw new LogicException("Unknown feature [{$feature}].");
        }

        $override = TenantFeatureOverride::query()
            ->where('tenant_id', $tenant->id)
            ->where('feature_key', $feature)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();

        if ($override) {
            return $override->value;
        }

        $plan = $tenant->subscription()->with('plan.features')->first()?->plan;

        return $plan ? $plan->featureValue($feature) : 0;
    }

    public function allows(Tenant $tenant, string $switch): bool
    {
        return $this->value($tenant, $switch) !== 0;
    }

    /** Current use, or null while the feature's phase has not shipped. */
    public function usage(Tenant $tenant, string $feature): ?int
    {
        return match ($feature) {
            'staff_users' => User::query()->where('tenant_id', $tenant->id)->staff()->where('is_active', true)->count(),
            'storage_mb' => (int) ceil($this->storedBytes($tenant) / 1048576),
            'branches' => Branch::query()->where('tenant_id', $tenant->id)->where('is_active', true)->count(),
            'merchants' => Merchant::query()->where('tenant_id', $tenant->id)->whereIn('status', [MerchantStatus::Active, MerchantStatus::Suspended])->count(),
            'riders' => User::query()->where('tenant_id', $tenant->id)->where('type', UserType::Rider)->where('is_active', true)->count(),
            'custom_domains' => $tenant->domains()->where('type', 'custom')->count(),
            'monthly_shipments', 'api_requests' => (int) DB::table('usage_counters')->where('tenant_id', $tenant->id)->where('feature', $feature)
                ->where('period', $this->month($tenant))->value('used'),
            default => null,
        };
    }

    /**
     * Checks the staff limit while holding a lock on the company, so two people
     * adding the last allowed account at the same moment cannot both succeed.
     */
    public function reserveStaffSeat(Tenant $tenant): void
    {
        $this->reserve($tenant, 'staff_users', __('Your plan includes :count staff accounts and all are in use. Deactivate someone or upgrade the plan.'));
    }

    public function reserveRider(Tenant $tenant): void
    {
        $this->reserve($tenant, 'riders', __('Your plan includes :count riders and all are in use. Deactivate one or upgrade the plan.'));
    }

    public function reserveBranch(Tenant $tenant): void
    {
        $this->reserve($tenant, 'branches', __('Your plan includes :count active branches and all are in use. Close one or upgrade the plan.'));
    }

    /** Unproved claims count too, or a company could hold any number of them. */
    public function reserveDomain(Tenant $tenant): void
    {
        $this->reserve($tenant, 'custom_domains', __('Your plan includes :count custom domains and all are in use. Remove one or upgrade the plan.'));
    }

    public function reserveMerchant(Tenant $tenant): void
    {
        $this->reserve($tenant, 'merchants', __('Your plan includes :count merchant accounts and all are in use. Upgrade the plan to add more.'));
    }

    /**
     * Counts shipments against this month's limit. One conditional update, so
     * parallel bookings cannot pass the limit. Cancelled shipments still count.
     */
    public function useShipments(Tenant $tenant, int $count): void
    {
        $this->count($tenant, 'monthly_shipments', $count, __('Your plan includes :count shipments a month and this would pass it. Upgrade the plan to book more.'));
    }

    /** One more request to the API this month. */
    public function useApiRequest(Tenant $tenant): void
    {
        $this->count($tenant, 'api_requests', 1, __('The plan of this company includes :count API requests a month and all are used.'));
    }

    private function count(Tenant $tenant, string $feature, int $count, string $message): void
    {
        $limit = $this->value($tenant, $feature);
        $row = ['tenant_id' => $tenant->id, 'feature' => $feature, 'period' => $this->month($tenant)];
        $add = fn () => DB::table('usage_counters')->where($row)
            ->when($limit !== null, fn ($q) => $q->whereRaw('used + ? <= ?', [$count, $limit]))
            ->update(['used' => DB::raw('used + '.$count), 'updated_at' => now()]);

        if ($add() === 1) {
            return;
        }

        DB::table('usage_counters')->insertOrIgnore([...$row, 'used' => 0, 'created_at' => now(), 'updated_at' => now()]);

        if ($add() !== 1) {
            throw new LimitReached(str_replace(':count', number_format((int) $limit), $message));
        }
    }

    public function reserveStorage(Tenant $tenant, int $bytes): void
    {
        $this->lock($tenant);
        $limit = $this->value($tenant, 'storage_mb');

        if ($limit !== null && $this->storedBytes($tenant) + $bytes > $limit * 1048576) {
            throw new LimitReached(__('This file does not fit in your plan\'s :size MB of storage.', ['size' => number_format($limit)]));
        }
    }

    private function reserve(Tenant $tenant, string $feature, string $message): void
    {
        $this->lock($tenant);
        $limit = $this->value($tenant, $feature);

        if ($limit !== null && $this->usage($tenant, $feature) >= $limit) {
            throw new LimitReached(str_replace(':count', number_format($limit), $message));
        }
    }

    private function month(Tenant $tenant): string
    {
        return now($tenant->timezone)->format('Y-m');
    }

    private function lock(Tenant $tenant): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Limits must be reserved inside a transaction.');
        }

        Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
    }

    private function storedBytes(Tenant $tenant): int
    {
        return (int) StoredFile::query()->where('tenant_id', $tenant->id)->sum('size');
    }
}
