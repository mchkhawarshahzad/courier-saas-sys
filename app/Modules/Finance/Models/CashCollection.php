<?php

namespace App\Modules\Finance\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Branches\Models\Branch;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\OfMerchant;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerStatement;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Money taken for one shipment, and where it is now.
 *
 * @property Carbon $collected_at
 */
class CashCollection extends Model
{
    use BelongsToTenant, HasPublicId, OfMerchant;

    protected $guarded = [];

    public const STATES = ['rider' => ['With the rider', 'warn'], 'partner' => ['With a delivery partner', 'warn'], 'handed' => ['Being counted', 'warn'], 'branch' => ['At the branch', 'info'], 'transit' => ['On the way', 'info'], 'reconciled' => ['Received', 'good'], 'reversed' => ['Taken back', 'mute']];

    /** Money the company holds itself, no longer a rider. */
    public const COUNTED = ['branch', 'transit', 'reconciled'];

    protected $casts = ['cod_amount' => 'decimal:4', 'charge_amount' => 'decimal:4', 'amount' => 'decimal:4', 'collected_at' => 'datetime'];

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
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

    /** @return BelongsTo<CashTransfer, $this> */
    public function handover(): BelongsTo
    {
        return $this->belongsTo(CashTransfer::class, 'handover_id');
    }

    /** @return BelongsTo<CashTransfer, $this> */
    public function remittance(): BelongsTo
    {
        return $this->belongsTo(CashTransfer::class, 'remittance_id');
    }

    /** @return BelongsTo<Partner, $this> who collected it for us */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<PartnerStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(PartnerStatement::class, 'partner_statement_id');
    }

    /** @return HasOne<SettlementItem, $this> */
    public function settled(): HasOne
    {
        return $this->hasOne(SettlementItem::class, 'live_cash_collection');
    }

    /** @return HasOne<Payout, $this> */
    public function payout(): HasOne
    {
        return $this->hasOne(Payout::class, 'live_collection');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }

    /**
     * Cash that receivers still have to pay: the receivable of a merchant. It is not money yet, so the ledger does not know it.
     *
     * @return Builder<Shipment>
     */
    public static function expected(): Builder
    {
        return Shipment::query()->whereNotNull('merchant_id')->where('cod_amount', '>', 0)
            ->whereIn('category', [StatusCategory::Booked, StatusCategory::Pickup, StatusCategory::Facility, StatusCategory::Transit, StatusCategory::OutForDelivery, StatusCategory::Failed, StatusCategory::Held])
            ->whereNotExists(fn ($q) => $q->from('cash_collections as c')->whereColumn('c.tenant_id', 'shipments.tenant_id')->whereColumn('c.shipment_id', 'shipments.id')->where('c.kind', 'delivery')->where('c.state', '!=', 'reversed'));
    }
}
