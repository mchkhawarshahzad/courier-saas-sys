<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a provider asks for an add-on, from a day on.
 *
 * @property Carbon $effective_from
 */
class AddonCost extends Model
{
    public const BASES = ['use' => 'Per use', 'month' => 'Per company and month', 'sale' => 'Per sale'];

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4', 'effective_from' => 'date'];

    /** @return BelongsTo<Addon, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }
}
