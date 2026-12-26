<?php

namespace App\Modules\Sla\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How soon parcels of a kind are to arrive, or to be brought to the door for the first time. */
class SlaPolicy extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['hours' => 'integer', 'skip_holds' => 'boolean', 'skip_closed_days' => 'boolean', 'is_active' => 'boolean'];

    public const KINDS = ['delivery' => 'Delivered', 'attempt' => 'First delivery attempt'];

    public const STARTS = ['booking' => 'Booking', 'received' => 'When we get the parcel'];

    /** @return BelongsTo<ServiceType, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class, 'service_type_id');
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** How exactly it names this shipment. Null when it is not meant for it. */
    public function fit(Shipment $s): ?int
    {
        $score = 0;

        foreach ([[$this->merchant_id, $s->merchant_id, 8], [$this->service_type_id, $s->service_type_id, 4], [$this->to_country, $s->receiver_country, 2], [$this->from_country, $s->sender_country, 1]] as [$wanted, $is, $weight]) {
            if ($wanted !== null) {
                if ((string) $wanted !== (string) $is) {
                    return null;
                }

                $score += $weight;
            }
        }

        return $score;
    }
}
