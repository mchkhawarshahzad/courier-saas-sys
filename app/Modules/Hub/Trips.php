<?php

namespace App\Modules\Hub;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Hub\Models\Trip;
use App\Modules\Hub\Models\TripStop;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Shipments\TrackingNumbers;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Linehaul: one vehicle and driver along two or more branches, carrying manifests between them. */
class Trips
{
    public function __construct(private readonly BranchAccess $access, private readonly TrackingNumbers $numbers, private readonly TenantContext $context) {}

    /**
     * @param  list<array{branch: int, at: ?CarbonInterface}>  $stops  in driving order
     * @param  array{driver?: ?Rider, driver_name?: ?string, driver_phone?: ?string, note?: ?string}  $details
     */
    public function plan(User $actor, Vehicle $vehicle, array $stops, array $details): Trip
    {
        $branches = array_column($stops, 'branch');

        if (count($stops) < 2 || count(array_unique($branches)) !== count($branches)) {
            throw new DomainRuleViolation(__('A trip has at least two different branches.'));
        }

        if (! array_filter($branches, fn ($id) => $this->access->sees($actor, $id))) {
            throw new DomainRuleViolation(__('Choose at least one branch you work with.'));
        }

        $times = array_values(array_filter(array_column($stops, 'at')));

        foreach (array_slice($times, 1) as $i => $time) {
            if ($time->lessThan($times[$i])) {
                throw new DomainRuleViolation(__('The times must follow the order of the stops.'));
            }
        }

        $driver = $details['driver'] ?? null;
        $name = $driver ? $driver->user->name : ($details['driver_name'] ?? null);

        if (blank($name)) {
            throw new DomainRuleViolation(__('Choose a rider or enter the name of the driver.'));
        }

        return DB::transaction(function () use ($vehicle, $stops, $details, $driver, $name) {
            $trip = Trip::create([
                'number' => TrackingNumbers::format('TRP{YY}{SEQ:6}', $this->numbers->reserve('trip', 1), '', now($this->context->tenantOrFail()->timezone)),
                'vehicle_id' => $vehicle->id, 'driver_id' => $driver?->id, 'driver_name' => $name, 'driver_phone' => $driver ? $driver->user->phone : ($details['driver_phone'] ?? null), 'note' => $details['note'] ?? null,
            ]);

            foreach ($stops as $i => $stop) {
                TripStop::create(['trip_id' => $trip->id, 'sequence' => $i + 1, 'branch_id' => $stop['branch'], 'planned_at' => $stop['at']]);
            }

            return $trip;
        });
    }

    public function cancel(Trip $trip): void
    {
        DB::transaction(function () use ($trip) {
            $locked = Trip::query()->lockForUpdate()->findOrFail($trip->id);

            if ($locked->status !== 'planned') {
                throw new DomainRuleViolation(__('This trip has started.'));
            }

            Manifest::query()->where('trip_id', $locked->id)->where('status', 'draft')->update(['trip_id' => null]);
            $locked->update(['status' => 'cancelled']);
        });
    }

    /** Leaves a branch with every manifest that starts there. */
    public function depart(User $actor, Trip $trip, TripStop $stop, Manifests $manifests): void
    {
        DB::transaction(function () use ($actor, $trip, $stop, $manifests) {
            [$locked, $stops] = $this->lock($actor, $trip, $stop);
            $here = $stops->firstWhere('id', $stop->id);

            if ($here->sequence > 1 && $here->arrived_at === null) {
                throw new DomainRuleViolation(__('Record the arrival at :branch first.', ['branch' => $here->branch->name]));
            }

            if ($here->is($stops->last())) {
                throw new DomainRuleViolation(__('This is the last stop of the trip.'));
            }

            if ($here->departed_at !== null) {
                return;
            }

            $locked->update(['status' => 'travelling']);
            $here->update(['departed_at' => now()]);

            foreach (Manifest::query()->where('trip_id', $locked->id)->where('from_branch_id', $here->branch_id)->where('status', 'draft')->orderBy('id')->get() as $manifest) {
                $manifests->send($actor, $manifest);
            }

            OperationsChanged::announce('hub');
        }, attempts: 3);
    }

    public function arrive(User $actor, Trip $trip, TripStop $stop): void
    {
        DB::transaction(function () use ($actor, $trip, $stop) {
            [$locked, $stops] = $this->lock($actor, $trip, $stop);
            $here = $stops->firstWhere('id', $stop->id);

            if ($here->arrived_at !== null || $here->sequence === 1) {
                return;
            }

            if ($stops->firstWhere('sequence', $here->sequence - 1)?->departed_at === null) {
                throw new DomainRuleViolation(__('The vehicle has not left the stop before this one.'));
            }

            $here->update(['arrived_at' => now()]);

            if ($here->is($stops->last())) {
                $locked->update(['status' => 'finished']);
            }

            OperationsChanged::announce('hub');
        }, attempts: 3);
    }

    /** @return array{0: Trip, 1: Collection<int, TripStop>} */
    private function lock(User $actor, Trip $trip, TripStop $stop): array
    {
        $locked = Trip::query()->lockForUpdate()->findOrFail($trip->id);

        if ($locked->status === 'cancelled') {
            throw new DomainRuleViolation(__('This trip was cancelled.'));
        }

        if ($stop->trip_id !== $locked->id || ! $this->access->sees($actor, $stop->branch_id)) {
            throw new DomainRuleViolation(__('This stop is not at a branch you work with.'));
        }

        return [$locked, TripStop::query()->with('branch')->where('trip_id', $locked->id)->orderBy('sequence')->get()];
    }
}
