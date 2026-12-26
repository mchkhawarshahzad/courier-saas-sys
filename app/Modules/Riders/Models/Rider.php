<?php

namespace App\Modules\Riders\Models;

use App\Core\Support\SeenByViewer;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $licence_expires_on
 * @property Carbon|null $last_seen_at
 */
class Rider extends Model
{
    use BelongsToTenant, SeenByViewer;

    public const AVAILABILITY = ['available' => ['On duty', 'good'], 'break' => ['On a break', 'warn'], 'off' => ['Off duty', 'mute'], 'inactive' => ['Deactivated', 'mute']];

    protected $guarded = [];

    protected $casts = ['on_break' => 'boolean', 'licence_expires_on' => 'date', 'last_seen_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return HasMany<RiderShift, $this> */
    public function shifts(): HasMany
    {
        return $this->hasMany(RiderShift::class)->orderBy('starts_at');
    }

    /** @return HasOne<RiderShift, $this> the shift the rider is checked in to */
    public function duty(): HasOne
    {
        return $this->hasOne(RiderShift::class)->ofMany(['starts_at' => 'max'], fn ($q) => $q->whereNotNull('checked_in_at')->whereNull('checked_out_at')->where('ends_at', '>', now()->subHours(6)));
    }

    /** @return HasMany<Run, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class)->orderBy('id');
    }

    /** @return BelongsToMany<Zone, $this> */
    public function zones(): BelongsToMany
    {
        return $this->belongsToMany(Zone::class, 'rider_zone', 'rider_id', 'delivery_zone_id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->whereIn('riders.branch_id', $ids));
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereHas('user', fn ($q) => $q->where('is_active', true));
    }

    public function availability(): string
    {
        return match (true) {
            ! $this->user->is_active => 'inactive',
            $this->duty === null => 'off',
            $this->on_break => 'break',
            default => 'available',
        };
    }

    public function may(string $work): bool
    {
        return $this->user->hasPermission($work === 'pickup' ? 'rider.pickups' : 'rider.deliveries');
    }
}
