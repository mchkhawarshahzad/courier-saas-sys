<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A company's one subscription. Its price is a copy taken when it was agreed,
 * so editing a plan never changes what an existing customer pays.
 *
 * @property SubscriptionStatus $status
 * @property BillingInterval $billing_interval
 * @property Carbon|null $trial_ends_at
 * @property Carbon $current_period_start
 * @property Carbon $current_period_end
 * @property Carbon|null $grace_ends_at
 * @property Carbon|null $ended_at
 */
class Subscription extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'status' => SubscriptionStatus::class,
        'billing_interval' => BillingInterval::class,
        'amount' => 'decimal:4',
        'trial_ends_at' => 'datetime',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'grace_ends_at' => 'datetime',
        'ended_at' => 'datetime',
        'cancel_at_period_end' => 'boolean',
    ];

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return HasMany<SubscriptionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class)->latest('id');
    }

    public function price(): Money
    {
        return Money::of($this->amount, $this->currency);
    }

    /** The moment the current status stops applying, if nothing is done. */
    public function deadline(): ?Carbon
    {
        return match ($this->status) {
            SubscriptionStatus::Trialing => $this->trial_ends_at,
            SubscriptionStatus::Active => $this->current_period_end,
            SubscriptionStatus::Grace => $this->grace_ends_at,
            default => null,
        };
    }
}
