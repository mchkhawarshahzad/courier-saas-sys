<?php

namespace App\Modules\Pricing\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A discount on freight for a time. Without a code it applies by itself.
 *
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 */
class Promotion extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['value' => 'decimal:4', 'maximum' => 'decimal:4', 'minimum_order' => 'decimal:4', 'starts_on' => 'date', 'ends_on' => 'date', 'is_active' => 'boolean'];

    /** @return BelongsTo<ServiceType, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class, 'service_type_id');
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function runs(string $day): bool
    {
        return $this->is_active && $this->starts_on->toDateString() <= $day && ($this->ends_on === null || $this->ends_on->toDateString() >= $day)
            && ($this->usage_limit === null || $this->used < $this->usage_limit);
    }
}
