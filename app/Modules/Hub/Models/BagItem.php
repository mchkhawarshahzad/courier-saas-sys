<?php

namespace App\Modules\Hub\Models;

use App\Modules\Shipments\Models\ShipmentPiece;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $added_at
 * @property Carbon|null $removed_at
 */
class BagItem extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['added_at' => 'datetime', 'removed_at' => 'datetime'];

    /** @return BelongsTo<ShipmentPiece, $this> */
    public function piece(): BelongsTo
    {
        return $this->belongsTo(ShipmentPiece::class, 'piece_id');
    }

    /** @return BelongsTo<Bag, $this> */
    public function bag(): BelongsTo
    {
        return $this->belongsTo(Bag::class);
    }
}
