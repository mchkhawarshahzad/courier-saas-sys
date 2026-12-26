<?php

namespace App\Modules\Dispatch;

use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Messaging\Happenings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The way through the open stops of a run, and when the rider is where. */
class Routes
{
    public function __construct(private readonly TenantContext $context, private readonly Distances $distances, private readonly Happenings $happenings) {}

    /**
     * Puts the open stops in the best order found, and says when each is reached.
     *
     * @return array{minutes: int, late: int} what the new order saves on the road, and how many stops are late in it
     */
    public function plan(Run $run): array
    {
        [$run, $doors, $settings, $from, $at] = $this->look($run);

        if ($doors->isEmpty()) {
            $this->nothing($run);

            return ['minutes' => 0, 'late' => 0];
        }

        // Asked for outside the transaction below: a slow routing server must not hold locks.
        [$minutes, $km] = $this->distances->table([$from, ...$doors->pluck('position')->all()], $settings);
        $order = new RouteOrder($minutes, $doors->map(fn (array $d) => [
            'service' => $d['service'], 'opens' => $d['opens'] ? max(0, $at->diffInSeconds($d['opens']) / 60) : 0.0,
            // What is too late already cannot be saved by driving round others.
            'closes' => $d['must'] && $d['must']->greaterThan($at) ? $at->diffInSeconds($d['must']) / 60 : null, 'urgent' => $d['urgent'],
        ])->all());
        $given = $doors->keys()->all();
        $best = $order->find($given);
        [$before, $after] = [$order->run($given), $order->run($best)];
        $way = 0.0;

        foreach ($best as $n => $d) {
            $way += $km[$n === 0 ? 0 : $best[$n - 1] + 1][$d + 1];
        }

        $sorted = collect($best)->map(fn (int $d) => $doors[$d]);
        $this->write($run, $sorted, $after['arrivals'], $after['end'], $way, $at, true);

        return ['minutes' => (int) round($before['driving'] - $after['driving']), 'late' => $sorted->filter(fn (array $d, int $n) => $d['must'] && $at->copy()->addSeconds((int) ($after['arrivals'][$n] * 60))->greaterThan($d['must']))->count()];
    }

    /** Counts the times again in the order as it is: after a result, or because time has passed. */
    public function refresh(Run $run): void
    {
        [$run, $doors, $settings, $from, $at] = $this->look($run);

        if ($run->status === 'finished' || $doors->isEmpty()) {
            $this->nothing($run);

            return;
        }

        [$minutes, $km] = $this->distances->legs([$from, ...$doors->pluck('position')->all()], $settings);
        [$clock, $arrivals] = [0.0, []];

        foreach ($doors as $n => $d) {
            $arrivals[] = $clock = max($clock + $minutes[$n], $d['opens'] ? $at->diffInSeconds($d['opens']) / 60 : 0);
            $clock += $d['service'];
        }

        $this->write($run, $doors, $arrivals, $clock, array_sum($km), $at, false);
    }

    /** After a change of the run, when it is saved. */
    public function refreshLater(int $run): void
    {
        DB::afterCommit(fn () => RefreshRoute::dispatch($this->context->idOrFail(), $run)->delay(2));
    }

    /**
     * Everything the way depends on. Stops at the same door are one.
     *
     * @return array{0: Run, 1: Collection<int, array{stops: list<RunStop>, position: ?array{0: float, 1: float}, service: float, opens: ?Carbon, must: ?Carbon, urgent: bool}>, 2: DeliverySettings, 3: array{0: float, 1: float}|null, 4: Carbon}
     */
    private function look(Run $run): array
    {
        $run = Run::query()->with('branch', 'rider')->findOrFail($run->id);
        $settings = DeliverySettings::current();
        $stops = $run->stops()->with('shipment', 'request.address')->get();
        $zone = $this->context->tenantOrFail()->timezone;
        $doors = $stops->filter(fn (RunStop $s) => $s->isOpen())->groupBy(function (RunStop $s) {
            $p = $s->place();

            // The old parcel of an exchange is collected where the new one is delivered.
            return $s->shipment?->relation === 'exchange' || $s->shipment?->relation === 'reverse' ? "exchange {$s->shipment->parent_id}" : mb_strtolower(implode('|', [$p['name'], ...$p['lines'], $p['window']]));
        })->map(function (Collection $same) use ($run, $settings, $zone) {
            $same = $same->sortBy(fn (RunStop $s) => $s->kind === 'pickup' ? 1 : 0)->values();
            $places = $same->map(fn (RunStop $s) => $s->place());
            $window = $places->pluck('window')->filter()->sort()->first();
            [$opens, $closes] = $window ? array_map(fn ($t) => Carbon::parse($run->date->toDateString().' '.$t, $zone)->utc(), explode('-', $window)) : [null, null];
            $promised = $same->where('kind', 'delivery')->map(fn (RunStop $s) => $s->shipment?->expected_delivery_at)->filter()->min();

            /** @var array{0: float, 1: float}|null $position */
            $position = $places->pluck('position')->filter()->first();

            return [
                'stops' => array_values($same->all()), 'position' => $position, 'service' => (float) $settings->stop_minutes + $same->count() - 1, 'opens' => $opens,
                'must' => $closes && $promised ? $closes->min($promised) : ($closes ?? $promised), 'urgent' => $same->contains(fn (RunStop $s) => (bool) $s->shipment?->is_priority),
            ];
        })->values()->toBase();

        $branch = $run->branch->latitude === null ? null : [(float) $run->branch->latitude, (float) $run->branch->longitude];

        if ($run->status !== 'started') {
            return [$run, $doors, $settings, $branch, Carbon::parse($run->date->toDateString().' '.$settings->starts_at, $zone)->utc()->max(now())];
        }

        $rider = $run->rider;
        $last = $stops->whereIn('status', ['done', 'failed'])->sortBy('closed_at')->last();
        $seen = $rider->last_latitude !== null && $rider->last_seen_at?->greaterThan($last->closed_at ?? $run->started_at ?? now()) ? [(float) $rider->last_latitude, (float) $rider->last_longitude] : null;

        return [$run, $doors, $settings, $seen ?? ($last ? $last->place()['position'] : null) ?? $branch, now()];
    }

    /**
     * @param  Collection<int, array{stops: list<RunStop>, position: ?array{0: float, 1: float}, service: float, opens: ?Carbon, must: ?Carbon, urgent: bool}>  $doors
     * @param  list<float>  $arrivals
     */
    private function write(Run $run, Collection $doors, array $arrivals, float $end, float $km, Carbon $at, bool $sort): void
    {
        $zone = $this->context->tenantOrFail()->timezone;
        DB::transaction(function () use ($run, $doors, $arrivals, $end, $km, $at, $sort, $zone) {
            $locked = Run::query()->lockForUpdate()->findOrFail($run->id);
            $open = RunStop::query()->where('run_id', $run->id)->whereIn('status', ['assigned', 'loaded'])->lockForUpdate()->get()->keyBy('id');
            $sequence = 100;

            foreach ($doors as $n => $door) {
                $arrives = $at->copy()->addSeconds((int) round($arrivals[$n] * 60));

                foreach ($door['stops'] as $stop) {
                    $values = ['arrives_at' => $arrives, 'must_by' => $door['must'], ...($sort ? ['sequence' => $sequence++] : [])];

                    // It will be late, and is not yet: the only moment when a warning helps. Said once.
                    if ($locked->status === 'started' && $door['must'] && $arrives->greaterThan($door['must']) && $door['must']->isFuture() && $open->get($stop->id)?->late_told_at === null && $open->has($stop->id)) {
                        $values['late_told_at'] = now();
                        $stop->kind === 'delivery' && $stop->shipment && $this->happenings->add('shipment.late', $stop->shipment->merchant_id, $stop->shipment->id, ['time' => $arrives->copy()->setTimezone($zone)->format('H:i')]);
                    }

                    // Closed or taken off while we were counting: it keeps what it has.
                    $open->get($stop->id)?->update($values);
                }
            }

            $locked->update([
                'route_km' => round($km, 2), 'route_source' => $this->distances->source, 'route_problem' => $this->distances->problem, 'route_unknown' => $doors->filter(fn ($d) => $d['position'] === null)->count(),
                'back_at' => $at->copy()->addSeconds((int) round($end * 60)), 'routed_at' => now(),
            ]);
        }, attempts: 3);
        OperationsChanged::announce('runs');
    }

    private function nothing(Run $run): void
    {
        $run->routed_at === null ?: $run->update(['route_km' => null, 'route_source' => null, 'route_problem' => null, 'route_unknown' => 0, 'back_at' => null]);
    }
}
