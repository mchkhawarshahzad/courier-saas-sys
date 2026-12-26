<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only history of a subscription. */
class SubscriptionEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:4',
        'period_end' => 'datetime',
        'from_status' => SubscriptionStatus::class,
        'to_status' => SubscriptionStatus::class,
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Subscription history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Subscription history cannot be deleted.'));
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function price(): Money
    {
        return Money::of($this->amount, $this->currency);
    }
}
