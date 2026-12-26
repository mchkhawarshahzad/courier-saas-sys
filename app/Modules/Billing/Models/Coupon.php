<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A discount: with a code that companies enter, or without one, for everybody it fits.
 *
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 */
class Coupon extends Model
{
    use HasPublicId;

    public const SCOPES = ['all' => 'Plans and add-ons', 'plans' => 'All plans', 'addons' => 'All add-ons', 'chosen' => 'Only the ones chosen below'];

    protected $guarded = [];

    protected $casts = ['percent' => 'decimal:4', 'amount' => 'decimal:4', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'is_active' => 'boolean', 'new_only' => 'boolean', 'invoices' => 'integer', 'max_companies' => 'integer'];

    /** @return HasMany<CouponItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CouponItem::class)->orderBy('id');
    }

    /** @return HasMany<CouponRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class)->orderBy('id');
    }

    public function describe(): string
    {
        $value = $this->percent !== null ? rtrim(rtrim($this->percent, '0'), '.').'%' : Money::of((string) $this->amount, (string) $this->currency)->format();
        $time = match ($this->invoices) {
            null => 'every invoice',
            1 => 'one invoice',
            default => "{$this->invoices} invoices",
        };

        return "{$value} off, {$time}";
    }

    public function isOpen(): bool
    {
        return $this->is_active && ! $this->starts_at?->isFuture() && ! $this->ends_at?->isPast();
    }

    public function covers(string $kind, ?int $planId, ?int $addonId): bool
    {
        return match ($this->scope) {
            'plans' => $kind === 'plan',
            'addons' => $kind === 'addon',
            'chosen' => $this->items->contains(fn (CouponItem $i) => ($kind === 'plan' && $i->plan_id !== null && $i->plan_id === $planId) || ($kind === 'addon' && $i->addon_id !== null && $i->addon_id === $addonId)),
            default => in_array($kind, ['plan', 'addon'], true),
        };
    }
}
