<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A coupon that a company uses.
 *
 * @property Carbon|null $ended_at
 */
class TenantCoupon extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['invoices_left' => 'integer', 'ended_at' => 'datetime'];

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
