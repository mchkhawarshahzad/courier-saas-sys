<?php

namespace App\Modules\Carriers\Models;

use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a carrier reported, in its own words.
 *
 * @property Carbon $happened_at
 */
class CarrierEvent extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['happened_at' => 'datetime'];

    /** @return BelongsTo<CarrierShipment, $this> */
    public function handover(): BelongsTo
    {
        return $this->belongsTo(CarrierShipment::class, 'handover_id');
    }

    /** @return BelongsTo<User, $this> who typed it in */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
