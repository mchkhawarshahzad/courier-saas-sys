<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Branches\Models\Branch;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\OfMerchant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** @property Carbon $received_on */
class Payment extends Model
{
    use BelongsToTenant, HasPublicId, OfMerchant;

    protected $guarded = [];

    protected $attributes = ['allocated' => '0.0000', 'is_reversed' => false];

    public const METHODS = ['cash' => 'Cash', 'bank' => 'Bank transfer', 'cod' => 'Taken from collected cash', 'claim' => 'Compensation'];

    protected $casts = ['amount' => 'decimal:4', 'allocated' => 'decimal:4', 'received_on' => 'date', 'is_reversed' => 'boolean'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->orderBy('id');
    }

    public function free(): Money
    {
        return $this->money('amount')->minus($this->money('allocated'));
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
