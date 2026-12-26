<?php

namespace App\Modules\Pricing\Models;

use App\Core\Support\Regions;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Freight of one service between two kinds of places.
 *
 * @property string $from_kind
 * @property string|null $from_country
 * @property string|null $from_city
 * @property int|null $from_zone_id
 * @property string $to_kind
 * @property string|null $to_country
 * @property string|null $to_city
 * @property int|null $to_zone_id
 */
class RateRule extends Model
{
    use BelongsToTenant;

    /** How exactly a side names its places. The higher number wins. */
    public const KINDS = ['any' => 0, 'country' => 1, 'zone' => 2, 'city' => 3];

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['free_km' => 'decimal:2', 'per_km' => 'decimal:4', 'extra_piece' => 'decimal:4', 'minimum' => 'decimal:4'];

    /** @return BelongsTo<ServiceType, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class, 'service_type_id');
    }

    /** @return HasMany<RateSlab, $this> lightest first, the open one last */
    public function slabs(): HasMany
    {
        return $this->hasMany(RateSlab::class)->orderByRaw('weight_to IS NULL')->orderBy('weight_to');
    }

    /** @return BelongsTo<PriceZone, $this> */
    public function fromZone(): BelongsTo
    {
        return $this->belongsTo(PriceZone::class, 'from_zone_id');
    }

    /** @return BelongsTo<PriceZone, $this> */
    public function toZone(): BelongsTo
    {
        return $this->belongsTo(PriceZone::class, 'to_zone_id');
    }

    public function place(string $side): string
    {
        $country = $this->getAttribute("{$side}_country");
        $zone = $side === 'from' ? $this->fromZone : $this->toZone;

        return match ($this->getAttribute("{$side}_kind")) {
            'country' => Regions::countries()[$country] ?? $country,
            'city' => $this->getAttribute("{$side}_city").', '.$country,
            'zone' => (string) $zone?->name,
            default => __('Anywhere'),
        };
    }
}
