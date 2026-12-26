<?php

namespace App\Modules\Pricing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line added to the freight. */
class RateSurcharge extends Model
{
    use BelongsToTenant;

    public const KINDS = ['fuel' => 'Fuel surcharge', 'remote' => 'Remote area', 'other' => 'Other surcharge', 'cod' => 'Cash on delivery fee', 'insurance' => 'Insurance', 'return' => 'Return charge'];

    public const BASES = ['freight' => '% of freight', 'fixed' => 'Fixed amount', 'kg' => 'Per kg', 'cod' => '% of the cash collected', 'value' => '% of the declared value'];

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['value' => 'decimal:4', 'minimum' => 'decimal:4', 'maximum' => 'decimal:4', 'is_taxable' => 'boolean'];

    /** @return BelongsTo<PriceZone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(PriceZone::class, 'price_zone_id');
    }

    public function isPercent(): bool
    {
        return in_array($this->basis, ['freight', 'cod', 'value'], true);
    }
}
