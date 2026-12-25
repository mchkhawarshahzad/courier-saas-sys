<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Cash that changes hands: a rider hands in to a branch, or a branch sends to another branch or the bank.
 *
 * @property Carbon $sent_at
 * @property Carbon|null $received_at
 */
class CashTransfer extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $attributes = ['status' => 'sent'];

    protected $casts = ['amount' => 'decimal:4', 'counted' => 'decimal:4', 'sent_at' => 'datetime', 'received_at' => 'datetime'];

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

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

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<CashCollection, $this> */
    public function collections(): HasMany
    {
        return $this->hasMany(CashCollection::class, $this->kind === 'handover' ? 'handover_id' : 'remittance_id')->orderBy('id');
    }

    /** @return HasOne<CashDifference, $this> */
    public function difference(): HasOne
    {
        return $this->hasOne(CashDifference::class);
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('from_branch_id', $ids)->orWhereIn('to_branch_id', $ids)));
    }

    public function destination(): string
    {
        return $this->to ? $this->to->name : ($this->bankAccount->name ?? '');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
