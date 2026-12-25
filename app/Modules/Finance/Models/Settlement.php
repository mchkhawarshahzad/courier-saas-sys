<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\OfMerchant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What a merchant gets for collected cash, after charges.
 *
 * @property Carbon|null $approved_at
 * @property Carbon|null $completed_at
 */
class Settlement extends Model
{
    use BelongsToTenant, HasPublicId, OfMerchant;

    protected $guarded = [];

    protected $attributes = ['paid' => '0.0000', 'status' => 'prepared'];

    public const STATES = ['prepared' => ['To approve', 'warn'], 'approved' => ['To pay out', 'info'], 'part_paid' => ['Partly paid', 'info'], 'completed' => ['Completed', 'good'], 'void' => ['Discarded', 'mute']];

    protected $casts = ['gross' => 'decimal:4', 'deductions' => 'decimal:4', 'net' => 'decimal:4', 'paid' => 'decimal:4', 'approved_at' => 'datetime', 'completed_at' => 'datetime'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return HasMany<SettlementItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SettlementItem::class)->orderBy('id');
    }

    /** @return HasMany<Payout, $this> */
    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class)->orderBy('id');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
