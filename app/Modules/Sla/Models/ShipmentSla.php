<?php

namespace App\Modules\Sla\Models;

use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The promise made for one shipment.
 *
 * @property Carbon|null $started_at
 * @property Carbon|null $due_at
 * @property Carbon|null $held_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $breached_at
 */
class ShipmentSla extends Model
{
    use BelongsToTenant;

    protected $table = 'shipment_slas';

    protected $guarded = [];

    protected $casts = ['hours' => 'integer', 'skip_holds' => 'boolean', 'skip_closed_days' => 'boolean', 'started_at' => 'datetime', 'due_at' => 'datetime', 'held_at' => 'datetime', 'ended_at' => 'datetime', 'breached_at' => 'datetime'];

    public const STATES = ['waiting' => ['Not started', 'mute'], 'running' => ['Running', 'info'], 'held' => ['Clock stopped', 'warn'], 'met' => ['Kept', 'good'], 'missed' => ['Missed', 'bad'], 'void' => ['Ended without delivery', 'mute']];

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<SlaPolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    /** @param Builder<self> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('state', ['waiting', 'running', 'held']);
    }

    public function isLate(): bool
    {
        return $this->breached_at !== null;
    }
}
