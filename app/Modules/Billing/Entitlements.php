<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Exceptions\LimitReached;
use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Identity\Models\User;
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
            default => null,
        };
    }

    /**
     * Checks the staff limit while holding a lock on the company, so two people
     * adding the last allowed account at the same moment cannot both succeed.
     */
    public function reserveStaffSeat(Tenant $tenant): void
    {
        $this->lock($tenant);
        $limit = $this->value($tenant, 'staff_users');

        if ($limit !== null && $this->usage($tenant, 'staff_users') >= $limit) {
            throw new LimitReached(__('Your plan includes :count staff accounts and all are in use. Deactivate someone or upgrade the plan.', ['count' => $limit]));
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
