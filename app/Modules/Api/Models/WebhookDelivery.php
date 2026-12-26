<?php

namespace App\Modules\Api\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One event for one endpoint.
 *
 * @property Carbon $created_at
 * @property Carbon|null $next_at
 */
class WebhookDelivery extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['waiting' => ['Waiting', 'warn'], 'sent' => ['Received', 'good'], 'failed' => ['Failed', 'bad']];

    protected $guarded = [];

    protected $attributes = ['state' => 'waiting', 'attempts' => 0];

    protected $casts = ['next_at' => 'datetime', 'sent_at' => 'datetime'];

    /** @return BelongsTo<WebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id');
    }
}
