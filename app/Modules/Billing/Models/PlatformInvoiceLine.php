<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One thing on an invoice, and what happens when it is paid.
 *
 * @property array<string, mixed>|null $effect_data
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 */
class PlatformInvoiceLine extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['quantity' => 'integer', 'unit_price' => 'decimal:4', 'amount' => 'decimal:4', 'discount' => 'decimal:4', 'net' => 'decimal:4', 'tax' => 'decimal:4', 'refunded_net' => 'decimal:4', 'refunded_tax' => 'decimal:4',
        'effect_data' => 'array', 'period_start' => 'datetime', 'period_end' => 'datetime'];

    /** @return BelongsTo<PlatformInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PlatformInvoice::class);
    }

    /** @return BelongsTo<Addon, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<TenantAddon, $this> */
    public function tenantAddon(): BelongsTo
    {
        return $this->belongsTo(TenantAddon::class);
    }
}
