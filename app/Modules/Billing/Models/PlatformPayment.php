<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money received from a company, or its credit put to use. Corrected by a refund, never by a change.
 *
 * @property Carbon $received_at
 */
class PlatformPayment extends Model
{
    use BelongsToTenant, HasPublicId;

    public const UPDATED_AT = null;

    public const METHODS = ['bank' => 'Bank transfer', 'cash' => 'Cash', 'other' => 'Other', 'stripe' => 'Card', 'credit' => 'Credit'];

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4', 'applied' => 'decimal:4', 'refunded' => 'decimal:4', 'received_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn (self $p) => array_diff(array_keys($p->getDirty()), ['refunded']) === [] ? null : throw new LogicException('A payment is never changed.'));
        static::deleting(fn () => throw new LogicException('A payment is never deleted.'));
    }

    /** @return BelongsTo<PlatformInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PlatformInvoice::class);
    }

    public function money(string $column = 'amount'): Money
    {
        return Money::of((string) $this->getAttribute($column), (string) $this->currency);
    }
}
