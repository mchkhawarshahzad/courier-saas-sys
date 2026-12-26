<?php

namespace App\Modules\Messaging\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message to one person by one way.
 *
 * @property array<string, string>|null $values
 * @property Carbon $created_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $read_at
 */
class Message extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['waiting' => ['Waiting', 'warn'], 'sent' => ['Sent', 'info'], 'delivered' => ['Delivered', 'good'], 'failed' => ['Failed', 'bad']];

    protected $guarded = [];

    protected $attributes = ['state' => 'waiting', 'attempts' => 0];

    protected $casts = ['values' => 'array', 'next_at' => 'datetime', 'sent_at' => 'datetime', 'delivered_at' => 'datetime', 'read_at' => 'datetime'];

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
