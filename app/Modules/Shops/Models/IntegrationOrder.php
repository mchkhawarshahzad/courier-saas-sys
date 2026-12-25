<?php

namespace App\Modules\Shops\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An order of a shop.
 *
 * @property array<string, mixed>|null $data see ShopAdapter::orders()
 * @property Carbon|null $ordered_at
 * @property Carbon|null $tell_next_at
 * @property Carbon|null $shipped_told_at
 */
class IntegrationOrder extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['waiting' => ['Waiting', 'info'], 'problem' => ['Problem', 'bad'], 'booked' => ['Booked', 'good'], 'ignored' => ['Left out', 'mute'], 'gone' => ['Closed in the shop', 'mute']];

    public const TOLD = ['waiting' => ['Telling the shop', 'info'], 'done' => ['The shop knows', 'good'], 'failed' => ['The shop does not know', 'bad']];

    protected $guarded = [];

    protected $attributes = ['state' => 'waiting', 'is_edited' => false, 'tell_attempts' => 0];

    protected $casts = ['data' => 'array', 'is_edited' => 'boolean', 'ordered_at' => 'datetime', 'tell_next_at' => 'datetime', 'shipped_told_at' => 'datetime'];

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
