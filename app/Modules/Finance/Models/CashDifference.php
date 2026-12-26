<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Counted and expected cash were not the same. Negative: money is missing.
 *
 * @property Carbon|null $decided_at
 */
class CashDifference extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $attributes = ['status' => 'open'];

    public const STATES = ['open' => ['To decide', 'bad'], 'paid' => ['Paid in', 'good'], 'deducted' => ['Taken from pay', 'good'], 'written_off' => ['Written off', 'mute'], 'returned' => ['Given back', 'good'], 'kept' => ['Booked as income', 'mute'], 'explained' => ['Explained', 'good']];

    protected $casts = ['amount' => 'decimal:4', 'decided_at' => 'datetime'];

    /** @return BelongsTo<CashTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(CashTransfer::class, 'cash_transfer_id');
    }

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isShort(): bool
    {
        return $this->money('amount')->isNegative();
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
