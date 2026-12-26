<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Money given back, over chosen lines of an invoice.
 *
 * @property Carbon|null $refunded_at
 * @property Carbon $created_at
 */
class PlatformRefund extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['asking' => ['On its way', 'warn'], 'done' => ['Done', 'good'], 'failed' => ['Failed', 'bad'], 'unsure' => ['Unknown', 'warn']];

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4', 'refunded_at' => 'datetime'];

    /** @return BelongsTo<PlatformPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PlatformPayment::class);
    }

    /** @return BelongsTo<PlatformInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PlatformInvoice::class);
    }

    /** @return HasMany<PlatformRefundLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PlatformRefundLine::class, 'refund_id')->orderBy('id');
    }

    public function money(string $column = 'amount'): Money
    {
        return Money::of((string) $this->getAttribute($column), (string) $this->currency);
    }
}
