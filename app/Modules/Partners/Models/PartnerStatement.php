<?php

namespace App\Modules\Partners\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierInvoice;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $through
 * @property Carbon|null $approved_at
 * @property Carbon|null $paid_at
 */
class PartnerStatement extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['prepared' => ['To approve', 'warn'], 'approved' => ['To settle', 'info'], 'paid' => ['Settled', 'good'], 'void' => ['Discarded', 'mute']];

    protected $guarded = [];

    protected $attributes = ['status' => 'prepared', 'adjustment' => '0.0000', 'charges' => '0.0000', 'collected' => '0.0000'];

    protected $casts = ['commissions' => 'decimal:4', 'charges' => 'decimal:4', 'collected' => 'decimal:4', 'adjustment' => 'decimal:4', 'net' => 'decimal:4', 'through' => 'date', 'approved_at' => 'datetime', 'paid_at' => 'datetime'];

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return HasMany<CommissionEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(CommissionEntry::class, 'statement_id')->orderBy('id');
    }

    /** @return HasMany<CarrierInvoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(CarrierInvoice::class)->orderBy('id');
    }

    /** @return HasMany<CashCollection, $this> */
    public function collections(): HasMany
    {
        return $this->hasMany(CashCollection::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<Branch, $this> */
    public function till(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'paid_branch_id');
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function bank(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'paid_bank_id');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
