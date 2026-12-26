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
 * @property Carbon|null $closed_at
 */
class Bag extends Model
{
    use BelongsToTenant, SeenByViewer;

    protected $guarded = [];

    protected $casts = ['closed_at' => 'datetime'];

    public const KINDS = ['forward' => 'Forward', 'return' => 'Returns'];

    public const STATES = ['open' => ['Open', 'info'], 'sealed' => ['Sealed', 'good'], 'travelling' => ['On the way', 'info'], 'arrived' => ['Arrived, sealed', 'warn'], 'emptied' => ['Emptied', 'mute']];

    /** @return BelongsTo<Branch, $this> */
    public function origin(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'origin_branch_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id');
    }

    /** @return HasMany<BagEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(BagEvent::class)->orderBy('id');
    }

    /** @return HasMany<BagItem, $this> what is in it now */
    public function contents(): HasMany
    {
        return $this->hasMany(BagItem::class)->whereNull('removed_at')->orderBy('id');
    }

    /** @return HasMany<BagItem, $this> everything that was ever in it */
    public function items(): HasMany
    {
        return $this->hasMany(BagItem::class)->orderBy('id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('bags.origin_branch_id', $ids)->orWhereIn('bags.destination_branch_id', $ids)));
    }
}
