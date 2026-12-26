<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The part of a refund that belongs to one line of the invoice.
 */
class PlatformRefundLine extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['net' => 'decimal:4', 'tax' => 'decimal:4'];

    /** @return BelongsTo<PlatformInvoiceLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PlatformInvoiceLine::class, 'line_id');
    }
}
