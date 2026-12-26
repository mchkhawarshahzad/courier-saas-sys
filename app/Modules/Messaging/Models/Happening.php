<?php

namespace App\Modules\Messaging\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something others want to know about.
 *
 * @property array<string, mixed> $data
 * @property Carbon $created_at
 */
class Happening extends Model
{
    use BelongsToTenant, HasPublicId;

    public const UPDATED_AT = null;

    /** kind => what a program is told; the names of webhook events */
    public const KINDS = [
        'shipment.booked' => 'A shipment was booked', 'shipment.status_changed' => 'A shipment changed its status', 'request.answered' => 'A request was accepted or declined',
        'settlement.completed' => 'A settlement was paid out', 'invoice.issued' => 'An invoice was issued', 'payment.received' => 'A payment was received',
    ];

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'spread_at' => 'datetime'];
}
