<?php

namespace App\Modules\Merchants\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property MerchantStatus $status
 * @property Carbon|null $decided_at
 */
class Merchant extends Model
{
    use BelongsToTenant, HasPublicId;

    /** Parcels a month, as applicants estimate it. */
    public const VOLUMES = ['1-50' => 'Up to 50', '51-300' => '51 to 300', '301-1000' => '301 to 1,000', '1000+' => 'More than 1,000'];

    public const BILLING_CYCLES = ['weekly' => 'Every week', 'monthly' => 'Every month', 'manual' => 'Only by hand'];

    public const SETTLEMENT_CYCLES = ['daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month', 'manual' => 'When asked for'];

    public const BILLING = ['cash' => 'Pays per shipment', 'account' => 'Billed to account', 'prepaid' => 'Prepaid balance'];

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

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<MerchantDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(MerchantDocument::class)->latest('id');
    }

    /** @return HasMany<Address, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * Merchants of a person's own branches, and those without a home branch.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->type === UserType::Merchant || $user->type === UserType::Customer) {
            $query->where('merchants.id', $user->merchant_id ?? 0);

            return;
        }

        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('merchants.branch_id')->orWhereIn('merchants.branch_id', $ids)));
    }

    /** @return HasMany<MerchantCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(MerchantCharge::class)->orderBy('id');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderBy('id');
    }

    /** @return HasMany<MerchantBankAccount, $this> */
    public function bankAccounts(): HasMany
    {
        return $this->hasMany(MerchantBankAccount::class)->orderByDesc('id');
    }
}
