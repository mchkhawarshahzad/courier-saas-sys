<?php

namespace App\Modules\Dispatch\Models;

use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $wanted_date
 * @property Carbon $occurred_at
 */
class DeliveryAttempt extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    /** Why a stop was not done: label, and what becomes of the parcel ("retry", "failed" or "damaged"). */
    public const REASONS = [
        'delivery' => [
            'unavailable' => ['Nobody there', 'retry'], 'closed' => ['Business closed', 'retry'], 'other_day' => ['Wants another day', 'retry'], 'wrong_address' => ['Wrong or incomplete address', 'retry'],
            'no_money' => ['Could not pay', 'retry'], 'refused' => ['Refused the parcel', 'failed'], 'damaged' => ['Parcel is damaged', 'damaged'],
        ],
        'pickup' => ['not_ready' => ['Parcels not ready', 'retry'], 'closed' => ['Business closed', 'retry'], 'wrong_address' => ['Wrong or incomplete address', 'retry'], 'unavailable' => ['Nobody there', 'retry']],
        'return' => ['unavailable' => ['Nobody there', 'retry'], 'closed' => ['Business closed', 'retry'], 'wrong_address' => ['Wrong or incomplete address', 'retry'], 'refused' => ['Refused the parcel', 'retry']],
    ];

    public const OUTCOMES = ['done' => ['Done', 'good'], 'part' => ['Part delivered', 'warn'], 'failed' => ['Not done', 'warn']];

    protected $guarded = [];

    protected $casts = ['wanted_date' => 'date', 'occurred_at' => 'datetime'];

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /** @return BelongsTo<RunStop, $this> */
    public function stop(): BelongsTo
    {
        return $this->belongsTo(RunStop::class, 'run_stop_id');
    }

    /** @return HasOne<ProofOfDelivery, $this> */
    public function proof(): HasOne
    {
        return $this->hasOne(ProofOfDelivery::class, 'attempt_id');
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->kind][$this->reason][0] ?? (string) $this->reason;
    }
}
