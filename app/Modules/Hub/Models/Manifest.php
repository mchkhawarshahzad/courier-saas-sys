<?php

namespace App\Modules\Hub\Models;

use App\Core\Support\SeenByViewer;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $received_at
 * @property Carbon|null $closed_at
 */
class Manifest extends Model
{
    use BelongsToTenant, SeenByViewer;

    protected $guarded = [];

    protected $casts = ['dispatched_at' => 'datetime', 'received_at' => 'datetime', 'closed_at' => 'datetime'];

    public const KINDS = ['forward' => 'Forward', 'return' => 'Returns'];

    public const STATES = ['draft' => ['Being made', 'mute'], 'dispatched' => ['On the way', 'info'], 'receiving' => ['Being received', 'warn'], 'closed' => ['Closed', 'good']];

    /** @return BelongsTo<Branch, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<User, $this> */
    public function dispatcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<ManifestItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ManifestItem::class)->orderBy('id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('manifests.from_branch_id', $ids)->orWhereIn('manifests.to_branch_id', $ids)));
    }
}
