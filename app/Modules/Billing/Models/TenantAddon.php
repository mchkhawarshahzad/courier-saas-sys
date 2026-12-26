<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An add-on that a company bought or was given. Its price is a copy taken when it was agreed.
 *
 * @property Carbon|null $starts_at
 * @property Carbon|null $period_end
 * @property Carbon|null $ended_at
 * @property Carbon $created_at
 */
class TenantAddon extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['pending' => ['Waiting for payment', 'warn'], 'active' => ['Active', 'good'], 'ended' => ['Ended', 'mute']];

    protected $guarded = [];

    protected $casts = ['quantity' => 'integer', 'amount' => 'decimal:4', 'usage_price' => 'decimal:4', 'starts_at' => 'datetime', 'period_end' => 'datetime', 'ended_at' => 'datetime', 'auto_renew' => 'boolean'];

    /** @return BelongsTo<Addon, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    public function isRecurring(): bool
    {
        return in_array($this->price_type, ['monthly', 'annual'], true);
    }

    /** For all pieces, per period. */
    public function price(): ?Money
    {
        return $this->amount === null || $this->currency === null ? null : Money::of($this->amount, $this->currency)->times($this->quantity);
    }
}
