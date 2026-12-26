<?php

namespace App\Modules\Partners\Models;

use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionRule extends Model
{
    use BelongsToTenant;

    public const EVENTS = ['booking' => 'Booking', 'delivery' => 'Delivery', 'revenue' => 'Share of revenue'];

    public const TYPES = ['percent' => 'Percent', 'fixed' => 'Fixed amount'];

    protected $guarded = [];

    protected $casts = ['value' => 'decimal:4'];

    /** @return BelongsTo<ServiceType, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class, 'service_type_id');
    }
}
