<?php

namespace App\Modules\Carriers\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CarrierInvoiceLine extends Model
{
    use BelongsToTenant, HasPublicId;

    /** The first two need no decision. */
    public const RESULTS = [
        'agreed' => ['As agreed', 'good'], 'cheaper' => ['Cheaper', 'good'], 'dearer' => ['Dearer', 'warn'], 'no_price' => ['No agreed price', 'warn'], 'unknown' => ['Not our parcel', 'bad'], 'repeated' => ['Charged before', 'bad'],
    ];

    protected $guarded = [];

    protected $casts = ['charged' => 'decimal:4', 'agreed' => 'decimal:4'];

    /** @return BelongsTo<CarrierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CarrierInvoice::class, 'invoice_id');
    }

    /** @return BelongsTo<CarrierShipment, $this> */
    public function handover(): BelongsTo
    {
        return $this->belongsTo(CarrierShipment::class, 'handover_id');
    }
}
