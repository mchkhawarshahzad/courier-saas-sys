<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Billing\FeatureCatalogue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something the platform sells beside a plan.
 */
class Addon extends Model
{
    use HasPublicId;

    public const KINDS = [
        'feature' => ['A feature or a higher limit', 'Switches a feature on, or adds to a limit.'],
        'carrier' => ['A carrier connector', 'Opens one carrier. While this add-on is on, companies need it to use that carrier.'],
        'credits' => ['Shipment credits', 'Shipments that are used after those of the plan.'],
        'metered' => ['Pay per use', 'Work goes on beyond the limit, and each use has a price that is billed monthly.'],
        'service' => ['A service', 'Something people do, such as training. Nothing switches on by itself.'],
    ];

    /** Limits that can be passed by paying per use, and what one use is called. */
    public const METERED = ['monthly_shipments' => 'shipment', 'api_requests' => 'API request'];

    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean', 'is_public' => 'boolean', 'feature_value' => 'integer', 'credits' => 'integer', 'validity_days' => 'integer', 'monthly_cap' => 'integer'];

    /** @return HasMany<AddonPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(AddonPrice::class)->orderBy('currency')->orderBy('id');
    }

    /** @return HasMany<AddonCost, $this> */
    public function costs(): HasMany
    {
        return $this->hasMany(AddonCost::class)->orderByDesc('effective_from')->orderBy('id');
    }

    /** @return HasMany<TenantAddon, $this> */
    public function holders(): HasMany
    {
        return $this->hasMany(TenantAddon::class)->orderBy('id');
    }

    public function price(string $type, string $currency): ?Money
    {
        return $this->prices->first(fn (AddonPrice $p) => $p->price_type === $type && $p->currency === $currency)?->money();
    }

    /** What one use is, for prices per use. */
    public function unit(): string
    {
        return $this->kind === 'carrier' ? 'parcel booked' : (self::METERED[$this->feature_key] ?? 'use');
    }

    /** More than one at a time makes no sense for something that is on or off. */
    public function isSingle(): bool
    {
        return in_array($this->kind, ['carrier', 'metered'], true) || ($this->kind === 'feature' && ($this->feature_value === null || FeatureCatalogue::isSwitch((string) $this->feature_key)));
    }

    /** What the buyer gets, in a few words. */
    public function gives(int $quantity = 1): string
    {
        return match ($this->kind) {
            'feature' => FeatureCatalogue::isSwitch((string) $this->feature_key) ? FeatureCatalogue::all()[$this->feature_key]['label'] : FeatureCatalogue::all()[$this->feature_key]['label'].': '.($this->feature_value === null ? 'unlimited' : '+'.FeatureCatalogue::describe((string) $this->feature_key, $this->feature_value * $quantity)),
            'carrier' => 'Carrier connector: '.strtoupper((string) $this->carrier),
            'credits' => number_format((int) $this->credits * $quantity).' shipments'.($this->validity_days ? ", valid {$this->validity_days} days" : ', no expiry'),
            'metered' => 'Beyond the limit, each '.$this->unit().' is billed'.($this->monthly_cap ? ', up to '.number_format($this->monthly_cap).' a month' : ''),
            default => 'Service',
        };
    }
}
