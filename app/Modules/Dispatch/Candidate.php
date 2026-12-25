<?php

namespace App\Modules\Dispatch;

use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;

/** A rider the planner may choose, with the load of the day so far. */
class Candidate
{
    /** @param  list<int>  $zones */
    public function __construct(
        public readonly Rider $rider,
        public readonly bool $works,
        public readonly array $zones,
        public int $stops,
        public float $kg,
        public int $pieces,
        private readonly ?float $maxKg,
        private readonly ?int $maxPieces,
    ) {}

    public function serves(?int $zone): bool
    {
        return $zone !== null && in_array($zone, $this->zones, true);
    }

    public function fits(Shipment $shipment, int $maxStops): bool
    {
        return $this->stops < $maxStops
            && ($this->maxKg === null || $this->kg + (float) $shipment->actual_weight <= $this->maxKg)
            && ($this->maxPieces === null || $this->pieces + $shipment->piece_count <= $this->maxPieces);
    }

    public function take(Shipment $shipment): void
    {
        $this->stops++;
        $this->kg += (float) $shipment->actual_weight;
        $this->pieces += $shipment->piece_count;
    }
}
