<?php

namespace App\Modules\Shipments\Models;

use App\Modules\Branches\Models\Branch;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property StatusCategory $category
 * @property Carbon $occurred_at
 */
class ShipmentEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['category' => StatusCategory::class, 'is_public' => 'boolean', 'occurred_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Shipment history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Shipment history cannot be deleted.'));
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<ShipmentAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(ShipmentAttachment::class, 'event_id');
    }
}
