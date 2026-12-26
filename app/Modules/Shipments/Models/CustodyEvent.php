<?php

namespace App\Modules\Shipments\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/** @property Carbon $occurred_at */
class CustodyEvent extends Model
{
    use BelongsToTenant;

    /** Why a piece changed hands. */
    public const CAUSES = [
        'start' => 'Booked', 'status' => 'Status changed', 'correction' => 'Status corrected', 'run' => 'Rider run', 'delivery' => 'Delivery', 'scan' => 'Scanned in',
        'manifest' => 'Manifest', 'settlement' => 'Difference settled', 'bag' => 'Bag opened', 'return' => 'Return', 'carrier' => 'Carrier',
    ];

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['occurred_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Custody history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Custody history cannot be deleted.'));
    }

    /** @return BelongsTo<ShipmentPiece, $this> */
    public function piece(): BelongsTo
    {
        return $this->belongsTo(ShipmentPiece::class, 'piece_id');
    }
}
