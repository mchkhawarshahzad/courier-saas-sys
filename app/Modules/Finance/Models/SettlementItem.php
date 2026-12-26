<?php

namespace App\Modules\Finance\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SettlementItem extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4', 'is_void' => 'boolean'];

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

    /** @return BelongsTo<MerchantCharge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(MerchantCharge::class, 'merchant_charge_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
