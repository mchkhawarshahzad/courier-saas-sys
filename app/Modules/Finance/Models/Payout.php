<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Branches\Models\Branch;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\OfMerchant;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money the company pays out.
 *
 * @property Carbon|null $paid_on
 */
class Payout extends Model
{
    use BelongsToTenant, HasPublicId, OfMerchant;

    protected $guarded = [];

    public const KINDS = ['settlement' => 'Settlement', 'sender' => 'Sender without account', 'rider' => 'Rider pay', 'refund' => 'Credit paid back', 'claim' => 'Compensation'];

    public const STATES = ['ordered' => ['Ordered', 'warn'], 'paid' => ['Paid', 'good'], 'failed' => ['Failed', 'bad']];

    protected $casts = ['amount' => 'decimal:4', 'paid_on' => 'date'];

    /** @return BelongsTo<Settlement, $this> */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }

    /** @return BelongsTo<CashCollection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(CashCollection::class, 'cash_collection_id');
    }

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<MerchantBankAccount, $this> */
    public function receiverAccount(): BelongsTo
    {
        return $this->belongsTo(MerchantBankAccount::class, 'merchant_bank_account_id');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
