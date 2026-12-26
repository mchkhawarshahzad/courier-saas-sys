<?php

namespace App\Modules\Carriers\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Billing\UsageMeter;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\Partner;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One shipment in the hands of another carrier. The row exists before the carrier is asked.
 *
 * @property Carbon|null $booked_at
 * @property Carbon|null $left_at
 * @property Carbon|null $cancel_asked_at
 * @property Carbon|null $asked_at
 * @property Carbon|null $ended_at
 */
class CarrierShipment extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = [
        'booking' => ['Being booked', 'info'], 'booked' => ['With the carrier', 'info'], 'unsure' => ['No answer', 'bad'], 'failed' => ['Refused', 'warn'], 'cancelled' => ['Cancelled', 'mute'], 'done' => ['Finished', 'good'],
    ];

    /** The carrier may have the parcel, so nobody else moves it. */
    public const OPEN = ['booking', 'booked', 'unsure'];

    protected $guarded = [];

    protected $casts = ['price' => 'decimal:4', 'booked_at' => 'datetime', 'left_at' => 'datetime', 'cancel_asked_at' => 'datetime', 'asked_at' => 'datetime', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        // However a booking comes about or ends, connectors that are billed by use hear of it.
        static::saved(function (self $handover) {
            if ($handover->wasRecentlyCreated || $handover->wasChanged('state')) {
                match ($handover->state) {
                    'booked' => app(UsageMeter::class)->carrier($handover),
                    'cancelled' => app(UsageMeter::class)->carrier($handover, cancelled: true),
                    default => null,
                };
            }
        });
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<CarrierAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CarrierAccount::class);
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function label(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'label_file_id');
    }

    /** @return HasMany<CarrierEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(CarrierEvent::class, 'handover_id')->orderBy('happened_at')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->state, self::OPEN, true);
    }

    public function money(): ?Money
    {
        return $this->price === null ? null : Money::of($this->price, (string) $this->currency);
    }
}
