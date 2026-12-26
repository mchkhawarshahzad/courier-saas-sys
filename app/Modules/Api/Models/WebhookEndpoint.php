<?php

namespace App\Modules\Api\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An address of a merchant that is told what happens.
 *
 * @property list<string> $events
 * @property string $secret
 * @property Carbon|null $failing_since
 */
class WebhookEndpoint extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['events' => 'array', 'secret' => 'encrypted', 'is_active' => 'boolean', 'failing_since' => 'datetime'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return HasMany<WebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'endpoint_id');
    }
}
