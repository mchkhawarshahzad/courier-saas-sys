<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money a company has with the platform: from a downgrade, or paid too much. The last entry holds the balance.
 *
 * @property Carbon $created_at
 */
class CreditEntry extends Model
{
    use BelongsToTenant;

    protected $table = 'tenant_credit_entries';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4', 'balance_after' => 'decimal:4'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('This record is never changed.'));
        static::deleting(fn () => throw new LogicException('This record is never deleted.'));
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
