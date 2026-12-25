<?php

namespace App\Modules\Dispatch;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Moment;
use App\Modules\Branches\BranchAccess;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\RiderApp\RiderPush;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Shipments\TrackingNumbers;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** Gives work to riders and keeps each run in order. */
class Dispatcher
{
    public function __construct(
        private readonly StatusMachine $machine,
        private readonly BranchAccess $access,
        private readonly TrackingNumbers $numbers,
        private readonly TenantContext $context,
        private readonly RiderManager $riders,
        private readonly DeliveryCodes $codes,
        private readonly RiderPush $push,
    ) {}

    /**
     * Parcels that wait for a rider: at the branch and ready to go out, or waiting to be collected.
     *
     * @return Builder<Shipment>
     */
    public function waiting(User $user, string $kind): Builder
    {
        $query = Shipment::query()->visibleTo($user)->whereNull('closed_at')->whereDoesntHave('openStop');

        return match ($kind) {
            'pickup' => $query->where(fn ($q) => $q->whereIn('status', ['pickup_requested', 'pickup_assigned'])
                ->orWhere(fn ($q) => $q->where('category', StatusCategory::Booked)->where(fn ($q) => $q->whereNotNull('pickup_date')->orWhereNotNull('relation')))),
            'return' => $query->where('category', StatusCategory::Returning)->whereNotNull('current_branch_id')->whereColumn('current_branch_id', 'origin_branch_id')->whereDoesntHave('pieces', fn ($q) => $q->where('holder_type', '!=', 'branch')),
            default => $query->whereNotNull('current_branch_id')->whereColumn('current_branch_id', 'destination_branch_id')->whereDoesntHave('pieces', fn ($q) => $q->whereNotIn('holder_type', ['branch', 'lost']))
                ->where(fn ($q) => $q->where('category', StatusCategory::Failed)
                    ->orWhereIn('status', DB::table('shipment_status_rules')->where('tenant_id', $this->context->idOrFail())->where('to_status', 'out_for_delivery')->select('from_status'))),
        };
    }

    /**
     * @param  list<string>  $shipments  ulids
     * @param  list<string>  $requests  ulids of accepted pickup requests
     */
    public function assign(User $actor, Rider $rider, string $date, array $shipments, array $requests = [], bool $overload = false): Run
    {
        return DB::transaction(function () use ($actor, $rider, $date, $shipments, $requests, $overload) {
            $rider = Rider::query()->with('user', 'vehicle', 'branch')->lockForUpdate()->findOrFail($rider->id);

            if (! $this->access->sees($actor, $rider->branch_id)) {
                throw new DomainRuleViolation(__('This rider works at a branch you do not see.'));
            }

            if (! $rider->user->is_active) {
                throw new DomainRuleViolation(__(':name is deactivated.', ['name' => $rider->user->name]));
            }

            $run = $this->run($rider, $date);
            $found = Shipment::query()->visibleTo($actor)->whereIn('ulid', $shipments)->orderBy('id')->lockForUpdate()->get();

            if ($found->count() !== count(array_unique($shipments))) {
                throw new DomainRuleViolation(__('Choose shipments from the list.'));
            }

            foreach ($found as $shipment) {
                $this->add($run, $rider, $shipment, $actor);
            }

            foreach (ShipmentRequest::query()->visibleTo($actor)->where('kind', 'pickup')->where('status', 'accepted')->whereIn('ulid', $requests)->lockForUpdate()->get() as $request) {
                $this->addRequest($run, $rider, $request, $actor);
            }

            $this->assertRoom($run, $rider, $overload);
            $this->arrange($run);
            OperationsChanged::announce('runs');
            $this->push->changed([$rider->user_id]);

            return $run;
        }, attempts: 3);
    }

    /** Only work that the rider does not hold yet can be taken off. */
    public function drop(User $actor, RunStop $stop, ?string $note = null): void
    {
        DB::transaction(function () use ($actor, $stop, $note) {
            $locked = RunStop::query()->with('run.rider', 'shipment')->lockForUpdate()->findOrFail($stop->id);
            $this->authorize($actor, $locked->run);

            if ($locked->status !== 'assigned' || $this->holds($locked)) {
                throw new DomainRuleViolation(__('The rider has this parcel. Scan it in at the branch to take it back.'));
            }

            $this->release($locked, $actor, $note);
            OperationsChanged::announce('runs');
            $this->push->changed([$locked->run->rider->user_id]);
        }, attempts: 3);
    }

    /** @param  list<string>  $order  ulids of the open stops, in the new order */
    public function reorder(User $actor, Run $run, array $order): void
    {
        DB::transaction(function () use ($actor, $run, $order) {
            $this->authorize($actor, $run);
            $stops = RunStop::query()->where('run_id', $run->id)->whereIn('status', ['assigned', 'loaded'])->lockForUpdate()->get()->keyBy('ulid');

            if (array_diff($order, $stops->keys()->all()) !== [] || count($order) !== $stops->count()) {
                throw new DomainRuleViolation(__('The run has changed. Load the page again.'));
            }

            foreach ($order as $i => $ulid) {
                $stops[$ulid]->update(['sequence' => 100 + $i]);
            }

            OperationsChanged::announce('runs');
            $this->push->changed([$run->rider->user_id]);
        });
    }

    /** Priority and early windows first; then always the nearest stop whose position is known. */
    public function arrange(Run $run): void
    {
        $open = RunStop::query()->with('shipment', 'request.address', 'run.branch')->where('run_id', $run->id)->whereIn('status', ['assigned', 'loaded'])->orderBy('sequence')->orderBy('id')->get();
        $branch = $run->branch;
        $at = $branch->latitude === null ? null : [(float) $branch->latitude, (float) $branch->longitude];
        $order = [];

        foreach ($open->groupBy(fn (RunStop $s) => ($s->shipment?->is_priority ? '0' : '1').($s->place()['window'] ?? '~'))->sortKeys() as $group) {
            while ($group->isNotEmpty()) {
                $next = $at === null ? $group->first() : $group->sortBy(fn (RunStop $s) => ($p = $s->place()['position']) ? Geo::km($at, $p) : INF)->first();
                $at = $next->place()['position'] ?? $at;
                $order[] = $next;
                $group = $group->reject(fn (RunStop $s) => $s->is($next));
            }
        }

        // The old parcel of an exchange is collected where the new one is delivered.
        foreach ($order as $i => $stop) {
            $stop->update(['sequence' => 100 + $i * 2]);
        }

        foreach ($open as $stop) {
            if ($stop->kind === 'pickup' && $stop->shipment?->relation === 'reverse' && ($twin = $open->first(fn (RunStop $o) => $o->shipment?->relation === 'exchange' && $o->shipment->parent_id === $stop->shipment->parent_id))) {
                $stop->update(['sequence' => $twin->refresh()->sequence + 1]);
            }
        }
    }

    /** @param  list<string>|null  $known  ulids of the stops the rider's phone had when it started without a connection */
    public function start(User $actor, Run $run, ?array $known = null): void
    {
        $codes = DB::transaction(function () use ($actor, $run, $known) {
            $locked = Run::query()->with('rider.user')->lockForUpdate()->findOrFail($run->id);
            $this->authorize($actor, $locked, own: true);

            if ($locked->status !== 'planned') {
                throw new DomainRuleViolation(__('This run has already started.'));
            }

            $stops = RunStop::query()->with('shipment')->where('run_id', $locked->id)->whereIn('status', ['assigned', 'loaded'])->lockForUpdate()->get();

            if ($known !== null) {
                // Added while the phone had no connection: the rider left without them.
                [$stops, $late] = $stops->partition(fn (RunStop $s) => $s->status === 'loaded' || $s->kind === 'pickup' || in_array($s->ulid, $known, true));
                $late->each(fn (RunStop $s) => $s->setRelation('run', $locked))->reject(fn (RunStop $s) => $this->holds($s))->each(fn (RunStop $s) => $this->release($s, $actor, __('The rider had already left')));
            }

            if ($stops->isEmpty()) {
                throw new DomainRuleViolation(__('There is nothing on this run yet.'));
            }

            $left = $stops->filter(fn (RunStop $s) => $s->kind !== 'pickup' && $s->status !== 'loaded');

            if ($left->isNotEmpty()) {
                throw new DomainRuleViolation(__('Not scanned yet: :numbers. Scan them, or take them off the run.', ['numbers' => $left->map(fn (RunStop $s) => $s->shipment?->tracking_no)->take(5)->join(', ').($left->count() > 5 ? ' …' : '')]));
            }

            $this->riders->checkIn($locked->rider);
            $locked->update(['status' => 'started', 'started_at' => Moment::now()]);
            $run->setRawAttributes($locked->getAttributes(), true);

            foreach ($stops->where('kind', '!=', 'pickup') as $stop) {
                $this->sendOut($stop, $locked, $actor);
            }

            OperationsChanged::announce('runs');

            return DeliverySettings::current()->needs_code ? $stops->where('kind', 'delivery')->pluck('shipment') : collect();
        }, attempts: 3);

        $codes->each(fn (?Shipment $s) => $s ? $this->codes->send($s) : null);
    }

    /** The parcel is in the rider's hands and the run is on the road. */
    public function sendOut(RunStop $stop, Run $run, User $actor): void
    {
        if ($stop->shipment !== null) {
            $this->machine->reach($stop->shipment, [$stop->kind === 'return' ? 'returning' : 'out_for_delivery'], $actor, [
                'operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "out:{$stop->ulid}")->toString(), 'cause' => 'run',
                'holder' => Holder::person($run->rider->user), 'remarks' => $run->number,
            ], ['return_initiated']);
        }
    }

    public function finish(User $actor, Run $run): void
    {
        DB::transaction(function () use ($actor, $run) {
            $locked = Run::query()->with('rider.user')->lockForUpdate()->findOrFail($run->id);
            $this->authorize($actor, $locked, own: true);

            if ($locked->status === 'finished') {
                return;
            }

            $open = RunStop::query()->where('run_id', $locked->id)->whereIn('status', ['assigned', 'loaded'])->count();

            if ($open > 0) {
                throw new DomainRuleViolation(trans_choice('{1} 1 stop has no result yet.|[2,*] :count stops have no result yet.', $open));
            }

            $held = $this->carried($locked);

            if ($held->isNotEmpty()) {
                throw new DomainRuleViolation(__('Still with the rider: :numbers. The branch must scan them in first.', ['numbers' => $held->pluck('barcode')->take(5)->join(', ').($held->count() > 5 ? ' …' : '')]));
            }

            $locked->update(['status' => 'finished', 'finished_at' => Moment::now()]);
            $run->setRawAttributes($locked->getAttributes(), true);
            OperationsChanged::announce('runs');
        }, attempts: 3);
    }

    /** @return Collection<int, ShipmentPiece> pieces of this run that the rider still has */
    public function carried(Run $run): Collection
    {
        return ShipmentPiece::query()->with('shipment')->where('holder_type', 'person')->where('holder_id', $run->rider->user_id)
            ->whereIn('shipment_id', RunStop::query()->where('run_id', $run->id)->whereNotNull('shipment_id')->select('shipment_id'))->orderBy('barcode')->get()->toBase();
    }

    public function authorize(User $actor, Run $run, bool $own = false): void
    {
        $may = ($own && $run->rider->user_id === $actor->id) || ($actor->hasPermission('dispatch.manage') && $this->access->sees($actor, $run->branch_id));

        if (! $may) {
            throw new DomainRuleViolation(__('This run is not yours.'));
        }
    }

    /**
     * Weight and pieces of a run against its vehicle.
     *
     * @return array{kg: float, pieces: int, stops: int, max_kg: ?float, max_pieces: ?int, max_stops: int}
     */
    public function load(Run $run): array
    {
        $sum = DB::table('run_stops as r')->join('shipments as s', 's.id', '=', 'r.shipment_id')->where('r.run_id', $run->id)->whereIn('r.status', ['assigned', 'loaded'])->selectRaw('COALESCE(SUM(s.actual_weight), 0) AS kg, COALESCE(SUM(s.piece_count), 0) AS pieces')->first();
        $vehicle = $run->vehicle;

        return [
            'kg' => (float) $sum->kg, 'pieces' => (int) $sum->pieces, 'stops' => RunStop::query()->where('run_id', $run->id)->whereIn('status', ['assigned', 'loaded'])->count(),
            'max_kg' => $vehicle?->capacity_kg === null ? null : (float) $vehicle->capacity_kg, 'max_pieces' => $vehicle?->capacity_pieces, 'max_stops' => DeliverySettings::current()->max_stops,
        ];
    }

    private function run(Rider $rider, string $date): Run
    {
        if ($date < now($this->context->tenantOrFail()->timezone)->toDateString()) {
            throw new DomainRuleViolation(__('Choose today or a later day.'));
        }

        return Run::query()->where('rider_id', $rider->id)->whereDate('date', $date)->where('status', '!=', 'finished')->first()
            ?? Run::create([
                'number' => TrackingNumbers::format('RUN{YY}{SEQ:6}', $this->numbers->reserve('run', 1), '', now($this->context->tenantOrFail()->timezone)),
                'rider_id' => $rider->id, 'vehicle_id' => $rider->vehicle_id, 'branch_id' => $rider->branch_id, 'date' => $date, 'status' => 'planned',
            ]);
    }

    private function add(Run $run, Rider $rider, Shipment $shipment, User $actor, ?ShipmentRequest $request = null): void
    {
        $open = RunStop::query()->with('run.rider')->where('open_shipment', $shipment->id)->lockForUpdate()->first();

        if ($open?->run_id === $run->id) {
            return;
        }

        if ($open !== null) {
            if ($open->status !== 'assigned' || $this->holds($open)) {
                throw new DomainRuleViolation(__(':number is already with a rider, on the run :run.', ['number' => $shipment->tracking_no, 'run' => $open->run->number]));
            }

            // Reassigned: the old stop stays in the history of the other run.
            $open->update(['status' => 'dropped', 'closed_at' => now(), 'note' => __('Moved to :run', ['run' => $run->number])]);
        }

        Engagements::assertFree($shipment);
        $kind = $this->kindFor($shipment, $rider);

        if (! $rider->may($kind)) {
            throw new DomainRuleViolation(__($kind === 'pickup' ? ':name does not collect parcels.' : ':name does not deliver parcels.', ['name' => $rider->user->name]));
        }

        $stop = RunStop::create(['run_id' => $run->id, 'kind' => $kind, 'shipment_id' => $shipment->id, 'shipment_request_id' => $request?->id, 'sequence' => 999]);

        if ($kind === 'pickup') {
            $this->machine->reach($shipment, ['pickup_assigned'], $actor, ['operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "assign:{$stop->ulid}")->toString()], ['pickup_requested']);
        }

        // An exchange collects the old parcel at the same door.
        if ($shipment->relation === 'exchange') {
            $back = Shipment::query()->where('parent_id', $shipment->parent_id)->where('relation', 'reverse')->whereIn('category', [StatusCategory::Booked, StatusCategory::Pickup])->whereDoesntHave('openStop')->lockForUpdate()->first();

            if ($back) {
                $twin = RunStop::create(['run_id' => $run->id, 'kind' => 'pickup', 'shipment_id' => $back->id, 'sequence' => 999]);
                $this->machine->reach($back, ['pickup_assigned'], $actor, ['operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "assign:{$twin->ulid}")->toString()], ['pickup_requested']);
            }
        }
    }

    private function addRequest(Run $run, Rider $rider, ShipmentRequest $request, User $actor): void
    {
        if (! $rider->may('pickup')) {
            throw new DomainRuleViolation(__(':name does not collect parcels.', ['name' => $rider->user->name]));
        }

        $shipments = Shipment::query()->whereIn('id', DB::table('shipment_request_items')->where('shipment_request_id', $request->id)->select('shipment_id'))
            ->whereIn('category', [StatusCategory::Booked, StatusCategory::Pickup])->where('status', '!=', 'picked_up')->orderBy('id')->lockForUpdate()->get();

        foreach ($shipments as $shipment) {
            $this->add($run, $rider, $shipment, $actor, $request);
        }

        if ($shipments->isEmpty()) {
            $other = RunStop::query()->with('run')->where('shipment_request_id', $request->id)->whereNull('shipment_id')->whereIn('status', ['assigned', 'loaded'])->lockForUpdate()->first();

            if ($other?->run_id !== $run->id) {
                $other?->update(['status' => 'dropped', 'closed_at' => now(), 'note' => __('Moved to :run', ['run' => $run->number])]);
                RunStop::create(['run_id' => $run->id, 'kind' => 'pickup', 'shipment_request_id' => $request->id, 'sequence' => 999]);
            }
        }
    }

    private function kindFor(Shipment $shipment, Rider $rider): string
    {
        if (in_array($shipment->category, [StatusCategory::Booked, StatusCategory::Pickup], true) && $shipment->status !== 'picked_up') {
            return 'pickup';
        }

        $elsewhere = $shipment->pieces()->where('holder_type', '!=', 'lost')->where(fn ($q) => $q->where('holder_type', '!=', 'branch')->orWhere('holder_id', '!=', $rider->branch_id))->exists();

        if ($elsewhere) {
            throw new DomainRuleViolation(__(':number is not at the rider\'s branch.', ['number' => $shipment->tracking_no]));
        }

        if ($shipment->category === StatusCategory::Returning) {
            return $shipment->origin_branch_id === $rider->branch_id ? 'return' : throw new DomainRuleViolation(__(':number must first go back to its origin branch.', ['number' => $shipment->tracking_no]));
        }

        return $this->machine->canReach($shipment, ['out_for_delivery']) ? 'delivery'
            : throw new DomainRuleViolation(__(':number is not ready for delivery.', ['number' => $shipment->tracking_no]));
    }

    private function assertRoom(Run $run, Rider $rider, bool $overload): void
    {
        $load = $this->load($run->load('vehicle'));

        if ($load['stops'] > $load['max_stops']) {
            throw new DomainRuleViolation(__('That makes :count stops. The most for one run is :max.', ['count' => $load['stops'], 'max' => $load['max_stops']]));
        }

        if (! $overload && (($load['max_kg'] !== null && $load['kg'] > $load['max_kg']) || ($load['max_pieces'] !== null && $load['pieces'] > $load['max_pieces']))) {
            throw new DomainRuleViolation(__('Too much for the vehicle of :name: :kg kg in :pieces pieces. Assign less, or tick "Allow overload".', ['name' => $rider->user->name, 'kg' => rtrim(rtrim(number_format($load['kg'], 2), '0'), '.'), 'pieces' => $load['pieces']]));
        }
    }

    private function release(RunStop $stop, User $actor, ?string $note): void
    {
        $stop->update(['status' => 'dropped', 'closed_at' => now(), 'note' => $note]);

        if ($stop->kind === 'pickup' && $stop->shipment?->status === 'pickup_assigned') {
            $this->machine->reach($stop->shipment, ['pickup_requested'], $actor, ['operation_id' => (string) Str::uuid(), 'remarks' => $note]);
        }
    }

    private function holds(RunStop $stop): bool
    {
        return $stop->shipment_id !== null && ShipmentPiece::query()->where('shipment_id', $stop->shipment_id)->where('holder_type', 'person')->where('holder_id', $stop->run->rider->user_id)->exists();
    }
}
