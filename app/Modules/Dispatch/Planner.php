<?php

namespace App\Modules\Dispatch;

use App\Core\Support\Period;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Support\Collection;

/** Proposes a rider for each waiting parcel. Nothing is assigned until a person confirms. */
class Planner
{
    /** Minutes from one door to the next. */
    private const DRIVE = 6;

    public function __construct(private readonly Dispatcher $dispatcher) {}

    /**
     * @param  Collection<int, Shipment>  $shipments
     * @return array<int, array{rider: ?Rider, reason: ?string, why: ?string}> by shipment id
     */
    public function propose(Collection $shipments, string $date, string $kind): array
    {
        $branchOf = fn (Shipment $s) => $kind === 'pickup' ? $s->origin_branch_id : $s->current_branch_id;
        $riders = $this->riders($shipments->map($branchOf)->filter()->unique()->values()->all(), $date);
        $zones = Zone::query()->where('is_active', true)->get()->groupBy('branch_id');
        $settings = DeliverySettings::current();
        $limit = $settings->max_stops;
        // The way to the next door is not known before the order is, so an average counts.
        $each = $settings->stop_minutes + self::DRIVE;
        $result = [];

        foreach ($shipments->sortBy(fn (Shipment $s) => [$s->is_priority ? 0 : 1, $s->delivery_window ?? '~', $s->id]) as $shipment) {
            $here = $riders->filter(fn (Candidate $c) => $c->rider->branch_id === $branchOf($shipment));
            $able = $here->filter(fn (Candidate $c) => $c->rider->may($kind));
            $duty = $able->filter(fn (Candidate $c) => $c->works);
            $zone = $kind === 'delivery' ? $zones->get($branchOf($shipment))?->first(fn (Zone $z) => $z->contains($shipment))?->id : null;
            // A rider without zones goes anywhere; one with zones stays in them.
            $near = $duty->filter(fn (Candidate $c) => $kind !== 'delivery' || $c->zones === [] || $c->serves($zone));
            $window = $kind === 'delivery' ? $shipment->delivery_window : $shipment->pickup_window;
            $free = $near->filter(fn (Candidate $c) => $c->fits($shipment, $limit));
            $best = $free->filter(fn (Candidate $c) => $c->hasTime($window, $each))->sortBy(fn (Candidate $c) => [$c->serves($zone) ? 0 : 1, $c->stops, $c->rider->id])->first();
            $why = $best?->why($zone);
            $best?->take($shipment, $window);
            $result[$shipment->id] = ['rider' => $best?->rider, 'why' => $why, 'reason' => match (true) {
                $best !== null => null,
                $here->isEmpty() => __('This branch has no riders'),
                $able->isEmpty() => __($kind === 'pickup' ? 'No rider here collects parcels' : 'No rider here delivers parcels'),
                $duty->isEmpty() => __('Nobody is on duty or planned for this day'),
                $near->isEmpty() => __('No rider for this area'),
                $free->isEmpty() => __('Every vehicle is full'),
                default => __('Nobody has time left between :window', ['window' => $window]),
            }];
        }

        return $result;
    }

    /**
     * @param  list<int>  $branches
     * @return Collection<int, Candidate>
     */
    private function riders(array $branches, string $date): Collection
    {
        [$from, $until] = Period::between($date, $date)->range();

        return Rider::query()->active()->whereIn('branch_id', $branches)->with(['user.roles.permissions', 'vehicle', 'zones', 'duty'])
            ->withExists(['shifts as is_planned' => fn ($q) => $q->where('starts_at', '<', $until)->where('ends_at', '>', $from)->whereNull('checked_out_at')])->orderBy('id')->get()
            ->toBase()->map(function (Rider $rider) use ($date) {
                $run = Run::query()->with('vehicle')->where('rider_id', $rider->id)->whereDate('date', $date)->where('status', '!=', 'finished')->first();
                $load = $run ? $this->dispatcher->load($run) : ['stops' => 0, 'kg' => 0.0, 'pieces' => 0];
                $vehicle = $run ? $run->vehicle : $rider->vehicle;

                return new Candidate(
                    $rider, $rider->duty !== null || (bool) $rider->getAttribute('is_planned'), $rider->zones->modelKeys(), $load['stops'], $load['kg'], $load['pieces'],
                    $vehicle?->capacity_kg === null ? null : (float) $vehicle->capacity_kg, $vehicle?->capacity_pieces,
                    $run ? $run->stops()->with('shipment', 'request.address')->whereIn('status', ['assigned', 'loaded'])->get()->countBy(fn (RunStop $s) => $s->place()['window'] ?? '')->except('')->all() : [],
                );
            });
    }
}
