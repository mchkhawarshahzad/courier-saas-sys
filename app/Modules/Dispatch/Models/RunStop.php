<?php

namespace App\Modules\Dispatch\Models;

use App\Core\Support\SeenByViewer;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $loaded_at
 * @property Carbon|null $closed_at
 */
class RunStop extends Model
{
    use BelongsToTenant, SeenByViewer;

    protected $guarded = [];

    protected $casts = ['loaded_at' => 'datetime', 'closed_at' => 'datetime'];

    public const KINDS = ['delivery' => 'Delivery', 'pickup' => 'Pickup', 'return' => 'Return to sender'];

    public const STATES = ['assigned' => ['Assigned', 'mute'], 'loaded' => ['With the rider', 'info'], 'done' => ['Done', 'good'], 'failed' => ['Not done', 'warn'], 'dropped' => ['Taken off', 'mute']];

    /** @return BelongsTo<Run, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<ShipmentRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ShipmentRequest::class, 'shipment_request_id');
    }

    /** @return HasMany<DeliveryAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class)->orderBy('id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereHas('run', fn ($q) => $q->visibleTo($user));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['assigned', 'loaded'], true);
    }

    /**
     * Where the rider goes: the receiver, or the sender for pickups and returns.
     *
     * @return array{name: string, company: ?string, phone: string, lines: list<string>, position: ?array{0: float, 1: float}, window: ?string}
     */
    public function place(): array
    {
        $shipment = $this->shipment;

        if ($shipment === null || ($this->kind === 'pickup' && $this->request?->address)) {
            $address = $this->request->address;

            return ['name' => $address->name, 'company' => $address->company, 'phone' => $address->phone, 'lines' => [$address->oneLine()], 'position' => null, 'window' => $this->request->wanted_window];
        }

        $party = $this->kind === 'delivery' ? 'receiver' : 'sender';

        return [
            'name' => $shipment->getAttribute("{$party}_name"), 'company' => $shipment->getAttribute("{$party}_company"), 'phone' => $shipment->getAttribute("{$party}_phone"),
            'lines' => $shipment->addressLines($party),
            'position' => $this->kind === 'delivery' && $shipment->receiver_latitude !== null ? [(float) $shipment->receiver_latitude, (float) $shipment->receiver_longitude] : null,
            'window' => $this->kind === 'delivery' ? $shipment->delivery_window : $shipment->pickup_window,
        ];
    }
}
