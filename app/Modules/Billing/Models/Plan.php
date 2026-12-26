<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\FeatureCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = ['is_public' => 'boolean', 'is_active' => 'boolean'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return HasMany<PlanPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class)->orderBy('currency')->orderByDesc('billing_interval');
    }

    /** @return HasMany<PlanFeature, $this> */
    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** @param Builder<self> $query */
    public function scopeForSale(Builder $query): void
    {
        $query->where('is_active', true)->where('is_public', true)->orderBy('sort_order')->orderBy('id');
    }

    public function priceFor(string $currency, BillingInterval $interval): ?Money
    {
        $price = $this->prices->first(
            fn (PlanPrice $p) => $p->currency === $currency && $p->billing_interval === $interval
        );

        return $price?->money();
    }

    /** A feature the plan does not mention is not included. */
    public function featureValue(string $key): ?int
    {
        $feature = $this->features->firstWhere('feature_key', $key);

        return $feature ? $feature->value : 0;
    }

    public function describeFeature(string $key): string
    {
        return FeatureCatalogue::describe($key, $this->featureValue($key));
    }
}
