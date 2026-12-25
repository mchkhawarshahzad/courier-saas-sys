<?php

namespace App\Modules\Merchants\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property MerchantStatus $status
 * @property Carbon|null $decided_at
 */
class Merchant extends Model
{
    use BelongsToTenant, HasPublicId;

    public const BILLING = ['cash' => 'Pays per shipment', 'account' => 'Billed to account'];

    protected $guarded = [];

    protected $attributes = ['status' => 'pending', 'billing_type' => 'cash'];

    protected $casts = ['status' => MerchantStatus::class, 'decided_at' => 'datetime'];

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Merchants of a person's own branches, and those without a home branch.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('merchants.branch_id')->orWhereIn('merchants.branch_id', $ids)));
    }
}
