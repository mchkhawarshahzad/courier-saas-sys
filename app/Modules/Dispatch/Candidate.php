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
        /** @var array<string, int> stops by time window */
        public array $windows = [],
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

    /** Whether the stops with the same time window can all be reached within it. */
    public function hasTime(?string $window, int $minutesPerStop): bool
    {
        if ($window === null) {
            return true;
        }

        [$from, $to] = array_map(fn ($t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2), explode('-', $window));

        return (($this->windows[$window] ?? 0) + 1) * $minutesPerStop <= $to - $from;
    }

    /** Why this rider, in the figures that decided. */
    public function why(?int $zone): string
    {
        $kg = fn (float $v) => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');

        return implode(', ', array_filter([
            $this->serves($zone) ? __('works in this area') : ($this->zones === [] ? __('goes anywhere') : null),
            $this->stops === 0 ? __('no stops yet') : trans_choice('{1} 1 stop so far|[2,*] :count stops so far', $this->stops),
            $this->maxKg === null ? null : __(':kg of :max kg', ['kg' => $kg($this->kg), 'max' => $kg($this->maxKg)]),
        ]));
    }

    public function take(Shipment $shipment, ?string $window): void
    {
        $window === null ?: $this->windows[$window] = ($this->windows[$window] ?? 0) + 1;
        $this->stops++;
        $this->kg += (float) $shipment->actual_weight;
        $this->pieces += $shipment->piece_count;
    }
}
