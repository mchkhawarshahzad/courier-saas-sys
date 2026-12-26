<?php

namespace App\Tenancy\Models;

use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Identity\Models\User;
use App\Tenancy\Enums\TenantStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A courier company. The root of tenancy, so it is not itself tenant-scoped.
 *
 * @property TenantStatus $status
 * @property array<string, string>|null $onboarding
 * @property Carbon|null $onboarded_at
 */
class Tenant extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = [
        'status' => TenantStatus::class,
        'onboarding' => 'array',
        'require_two_factor' => 'boolean',
        'purged_at' => 'datetime',
        'onboarded_at' => 'datetime',
        'approved_at' => 'datetime',
        'suspended_at' => 'datetime',
        'terminated_at' => 'datetime',
    ];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return HasMany<TenantDomain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(TenantDomain::class);
    }

    /** @return HasOne<TenantDomain, $this> */
    public function primaryDomain(): HasOne
    {
        return $this->hasOne(TenantDomain::class)->where('is_primary', true);
    }

    /** @return HasOne<Subscription, $this> */
    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<TenantFeatureOverride, $this> */
    public function featureOverrides(): HasMany
    {
        return $this->hasMany(TenantFeatureOverride::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function requestedPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'requested_plan_id');
    }

    /** Absolute URL on this company's own host, usable from any host or a queue worker. */
    public function url(string $path = '/'): string
    {
        $base = parse_url((string) config('app.url'));
        $port = isset($base['port']) ? ':'.$base['port'] : '';
        $this->loadMissing('primaryDomain'); // also for one of many
        $host = $this->primaryDomain ? $this->primaryDomain->host : $this->slug.'.'.config('platform.central_domain');

        return ($base['scheme'] ?? 'https').'://'.$host.$port.'/'.ltrim($path, '/');
    }
}
