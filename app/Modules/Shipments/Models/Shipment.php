<?php

namespace App\Modules\Shipments\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Core\Support\Regions;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierEvent;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * @property StatusCategory $category
 * @property Carbon $created_at
 * @property Carbon|null $pickup_date
 * @property Carbon|null $delivery_date
 * @property Carbon|null $expected_delivery_at
 * @property Carbon $status_changed_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $closed_at
 */
class Shipment extends Model
{
    use BelongsToTenant, HasPublicId;

    public const PAYMENT = ['sender_cash' => 'Paid by sender', 'receiver_pays' => 'Paid by receiver', 'account' => 'Merchant account'];

    public const SOURCES = ['panel' => 'Office', 'counter' => 'Branch counter', 'import' => 'File import', 'portal' => 'Merchant portal', 'website' => 'Website', 'return' => 'Return', 'api' => 'API', 'shop' => 'Shop'];

    /** How a shipment belongs to the one it came from. */
    public const RELATIONS = ['part' => 'Part of', 'reverse' => 'Collected back for', 'exchange' => 'Exchange for'];

    public const PICKUP_WINDOWS = ['09:00-12:00', '12:00-15:00', '15:00-18:00', '18:00-21:00'];

    protected $guarded = [];

    protected $casts = [
        'category' => StatusCategory::class, 'is_insured' => 'boolean', 'is_priority' => 'boolean', 'pickup_date' => 'date', 'delivery_date' => 'date', 'expected_delivery_at' => 'datetime',
        'status_changed_at' => 'datetime', 'delivered_at' => 'datetime', 'closed_at' => 'datetime',
        'actual_weight' => 'decimal:3', 'volumetric_weight' => 'decimal:3', 'chargeable_weight' => 'decimal:3',
        'declared_value' => 'decimal:4', 'cod_amount' => 'decimal:4', 'total_amount' => 'decimal:4',
    ];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<ServiceType, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class, 'service_type_id');
    }

    /** @return BelongsTo<ParcelCategory, $this> */
    public function parcelCategory(): BelongsTo
    {
        return $this->belongsTo(ParcelCategory::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function origin(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'origin_branch_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'current_branch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    /** @return HasMany<RunStop, $this> */
    public function stops(): HasMany
    {
        return $this->hasMany(RunStop::class)->orderBy('id');
    }

    /** @return HasOne<RunStop, $this> the run it is on now */
    public function openStop(): HasOne
    {
        return $this->hasOne(RunStop::class, 'open_shipment');
    }

    /** @return HasMany<ProofOfDelivery, $this> */
    public function proofs(): HasMany
    {
        return $this->hasMany(ProofOfDelivery::class)->orderBy('id');
    }

    /** @return HasMany<ShipmentReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(ShipmentReturn::class)->orderBy('id');
    }

    /** @return HasMany<CustodyEvent, $this> */
    public function custody(): HasMany
    {
        return $this->hasMany(CustodyEvent::class)->orderBy('id');
    }

    /** @return HasMany<ShipmentPiece, $this> */
    public function pieces(): HasMany
    {
        return $this->hasMany(ShipmentPiece::class)->orderBy('piece_no');
    }

    /** @return HasMany<ShipmentCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(ShipmentCharge::class)->orderBy('position');
    }

    /** @return HasManyThrough<CarrierEvent, CarrierShipment, $this> what other carriers reported about it */
    public function carrierEvents(): HasManyThrough
    {
        return $this->hasManyThrough(CarrierEvent::class, CarrierShipment::class, 'shipment_id', 'handover_id')->orderBy('happened_at')->orderBy('carrier_events.id');
    }

    /** @return HasMany<ShipmentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->orderBy('id');
    }

    /** @return HasMany<ShipmentAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(ShipmentAttachment::class);
    }

    /**
     * Staff: shipments that start at, end at or are now in one of their branches.
     * Merchants and customers: their own.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->type === UserType::Merchant || $user->type === UserType::Customer) {
            $user->type === UserType::Merchant
                ? $query->where('shipments.merchant_id', $user->merchant_id ?? 0)
                : $query->where('shipments.customer_id', $user->id);

            return;
        }

        if ($user->type === UserType::Rider) {
            // Only what was given to this rider.
            $query->whereHas('stops', fn ($q) => $q->where('status', '!=', 'dropped')->whereHas('run', fn ($q) => $q->visibleTo($user)));

            return;
        }

        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q
            ->whereIn('shipments.origin_branch_id', $ids)
            ->orWhereIn('shipments.destination_branch_id', $ids)
            ->orWhereIn('shipments.current_branch_id', $ids)));
    }

    /** @param Builder<self> $query */
    public function scopeDelayed(Builder $query): void
    {
        $query->whereNull('shipments.closed_at')->where('shipments.expected_delivery_at', '<', now());
    }

    /** In the panel, a shipment outside the person's branches does not exist. */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $user = Auth::guard('web')->user();
        $query = parent::resolveRouteBindingQuery($query, $value, $field);

        if ($user instanceof User) {
            $this->scopeVisibleTo($query, $user);

            return $query;
        }

        return $query->whereRaw('0 = 1');
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function isDelayed(): bool
    {
        return ! $this->isClosed() && $this->expected_delivery_at !== null && $this->expected_delivery_at->isPast();
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }

    /** What the receiver pays at the door. */
    public function dueOnDelivery(): Money
    {
        $due = $this->money('cod_amount');

        return $this->payment_method === 'receiver_pays' ? $due->plus($this->money('total_amount')) : $due;
    }

    /** @return list<string> */
    public function addressLines(string $party): array
    {
        $get = fn (string $k) => $this->getAttribute("{$party}_{$k}");

        return array_values(array_filter([
            $get('line1'), $get('line2'),
            implode(', ', array_filter([$get('city'), $get('state'), $get('postal_code')])),
            Regions::countries()[$get('country')] ?? $get('country'),
        ]));
    }
}
