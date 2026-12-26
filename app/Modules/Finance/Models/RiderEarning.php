<?php

namespace App\Modules\Finance\Models;

use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon $earned_at */
class RiderEarning extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $attributes = ['is_reversed' => false];

    protected $casts = ['amount' => 'decimal:4', 'is_reversed' => 'boolean', 'earned_at' => 'datetime'];

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<Payout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class);
    }
}
