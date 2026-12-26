<?php

namespace App\Modules\Partners\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A company we share money with: a franchise with branches of ours, or one that delivers for us. */
class Partner extends Model
{
    use BelongsToTenant, HasPublicId;

    public const KINDS = ['franchise' => 'Franchise', 'delivery' => 'Delivery partner'];

    protected $guarded = [];

    protected $attributes = ['is_active' => true];

    protected $casts = ['is_active' => 'boolean'];

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class)->orderBy('name');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<PartnerAgreement, $this> */
    public function agreements(): HasMany
    {
        return $this->hasMany(PartnerAgreement::class)->orderByDesc('starts_on');
    }

    /** @return HasMany<CommissionEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(CommissionEntry::class);
    }

    /** @return HasMany<PartnerStatement, $this> */
    public function statements(): HasMany
    {
        return $this->hasMany(PartnerStatement::class)->orderByDesc('id');
    }

    /**
     * Whoever sees every branch sees every partner. Others see a franchise only if all of its branches are theirs.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q->where('partners.owner_id', $user->id)->orWhere(fn ($q) => $q->whereHas('branches')->whereDoesntHave('branches', fn ($b) => $b->whereNotIn('branches.id', $ids)))));
    }
}
