<?php

namespace App\Modules\Dispatch\Models;

use App\Core\Support\SeenByViewer;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\Vehicle;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $date
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $back_at
 * @property Carbon|null $routed_at
 */
class Run extends Model
{
    use BelongsToTenant, SeenByViewer;

    protected $guarded = [];

    protected $casts = ['date' => 'date', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'back_at' => 'datetime', 'routed_at' => 'datetime'];

    public const STATES = ['planned' => ['Planned', 'mute'], 'started' => ['On the road', 'info'], 'finished' => ['Finished', 'good']];

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<RunStop, $this> */
    public function stops(): HasMany
    {
        return $this->hasMany(RunStop::class)->orderBy('sequence')->orderBy('id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->type === UserType::Rider) {
            $query->whereHas('rider', fn ($q) => $q->where('user_id', $user->id));

            return;
        }

        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->whereIn('runs.branch_id', $ids));
    }

    public function isOpen(): bool
    {
        return $this->status !== 'finished';
    }
}
