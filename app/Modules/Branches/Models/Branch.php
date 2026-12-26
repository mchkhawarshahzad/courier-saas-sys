<?php

namespace App\Modules\Branches\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Enums\BranchType;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\Partner;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property BranchType $type
 * @property array<string, array{0: string, 1: string}|null>|null $opening_hours weekday => [open, close], or null when closed
 */
class Branch extends Model
{
    use BelongsToTenant, HasPublicId;

    public const WEEKDAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    protected $guarded = [];

    protected $attributes = ['is_active' => true, 'type' => 'branch'];

    protected $casts = ['type' => BranchType::class, 'opening_hours' => 'array', 'is_active' => 'boolean'];

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** @return BelongsTo<Partner, $this> the franchise that runs it */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'branch_user')->withPivot('scope');
    }

    /** @return HasMany<BranchCoverage, $this> */
    public function coverage(): HasMany
    {
        return $this->hasMany(BranchCoverage::class);
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->whereIn('branches.id', $ids));
    }

    public function title(): string
    {
        return "{$this->code} · {$this->name}";
    }
}
