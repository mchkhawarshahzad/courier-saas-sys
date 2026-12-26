<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A number of shipments a company bought in advance.
 *
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 */
class ShipmentCredit extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['granted' => 'integer', 'remaining' => 'integer', 'expires_at' => 'datetime'];

    /** @return BelongsTo<TenantAddon, $this> */
    public function tenantAddon(): BelongsTo
    {
        return $this->belongsTo(TenantAddon::class);
    }
}
