<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/** @property Carbon $charged_on */
class MerchantCharge extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $attributes = ['is_reversed' => false];

    public const KINDS = ['shipping' => 'Shipping', 'return' => 'Return'];

    protected $casts = ['net' => 'decimal:4', 'tax' => 'decimal:4', 'amount' => 'decimal:4', 'is_prepaid' => 'boolean', 'is_reversed' => 'boolean', 'charged_on' => 'date'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return HasOne<SettlementItem, $this> */
    public function settled(): HasOne
    {
        return $this->hasOne(SettlementItem::class, 'live_merchant_charge');
    }

    /**
     * Not on an invoice yet, and not being settled.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('is_reversed', false)->whereNull('invoice_id')->whereDoesntHave('settled');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
