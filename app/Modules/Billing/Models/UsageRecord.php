<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something used that has a price, a cost, or both. Counted once per source.
 *
 * @property Carbon $occurred_at
 */
class UsageRecord extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['quantity' => 'integer', 'unit_price' => 'decimal:4', 'occurred_at' => 'datetime'];

    /** @return BelongsTo<Addon, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }
}
