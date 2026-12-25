<?php

namespace App\Modules\Pricing\Models;

use App\Core\Support\HasPublicId;
use App\Core\Support\LocalTime;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property Carbon|null $effective_from
 * @property Carbon|null $effective_to
 * @property Carbon|null $published_at
 */
class RateCardVersion extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['draft' => 'Draft', 'current' => 'In use', 'scheduled' => 'Planned', 'retired' => 'Ended'];

    protected $guarded = [];

    protected $casts = ['weight_step' => 'decimal:3', 'effective_from' => 'date', 'effective_to' => 'date', 'published_at' => 'datetime'];

    protected static function booted(): void
    {
        // Prices that were published are evidence for the shipments booked with them.
        static::updating(function (self $version) {
            if ($version->getOriginal('status') !== 'draft' && array_diff(array_keys($version->getDirty()), ['effective_to', 'updated_at']) !== []) {
                throw new LogicException('A published price list cannot be changed.');
            }
        });
        static::deleting(fn (self $version) => $version->status === 'draft' ? null : throw new LogicException('A published price list cannot be deleted.'));
    }

    /** @return BelongsTo<RateCard, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(RateCard::class, 'rate_card_id');
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** @return HasMany<RateRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(RateRule::class)->orderBy('position');
    }

    /** @return HasMany<RateSurcharge, $this> */
    public function surcharges(): HasMany
    {
        return $this->hasMany(RateSurcharge::class)->orderBy('position');
    }

    public function validOn(string $day): bool
    {
        return $this->status === 'published' && ($this->effective_from === null || $this->effective_from->toDateString() <= $day)
            && ($this->effective_to === null || $this->effective_to->toDateString() >= $day);
    }

    public function state(): string
    {
        $today = now(LocalTime::timezone())->toDateString();

        return match (true) {
            $this->status === 'draft' => 'draft',
            $this->validOn($today) => 'current',
            $this->effective_from !== null && $this->effective_from->toDateString() > $today => 'scheduled',
            default => 'retired',
        };
    }
}
