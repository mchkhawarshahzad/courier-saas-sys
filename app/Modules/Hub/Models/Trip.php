<?php

namespace App\Modules\Hub\Models;

use App\Core\Support\SeenByViewer;
use App\Modules\Branches\BranchAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\Vehicle;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Trip extends Model
{
    use BelongsToTenant, SeenByViewer;

    protected $guarded = [];

    public const STATES = ['planned' => ['Planned', 'mute'], 'travelling' => ['On the way', 'info'], 'finished' => ['Finished', 'good'], 'cancelled' => ['Cancelled', 'mute']];

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<Rider, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Rider::class, 'driver_id');
    }

    /** @return HasMany<TripStop, $this> */
    public function stops(): HasMany
    {
        return $this->hasMany(TripStop::class)->orderBy('sequence');
    }

    /** @return HasMany<Manifest, $this> */
    public function manifests(): HasMany
    {
        return $this->hasMany(Manifest::class)->orderBy('id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->whereHas('stops', fn ($q) => $q->whereIn('branch_id', $ids)));
    }

    public function route(): string
    {
        return $this->stops->map(fn (TripStop $s) => $s->branch->code)->join(' → ');
    }
}
