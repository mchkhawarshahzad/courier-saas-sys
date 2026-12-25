<?php

namespace App\Modules\Finance\Models;

use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['net' => 'decimal:4', 'tax' => 'decimal:4', 'amount' => 'decimal:4'];

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<MerchantCharge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(MerchantCharge::class, 'merchant_charge_id');
    }
}
