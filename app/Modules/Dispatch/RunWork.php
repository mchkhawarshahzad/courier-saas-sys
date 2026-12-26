<?php

namespace App\Modules\Dispatch;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Moment;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Custody;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** What happens on a run. Done by the rider, or by a dispatcher in the rider's name. */
class RunWork
{
    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly DeliveryRecorder $recorder,
        private readonly StatusMachine $machine,
        private readonly Custody $custody,
        private readonly ShipmentMoney $money,
    ) {}

    /** One piece goes from the branch to the rider. Returns the stop it belongs to. */
    public function load(User $actor, Run $run, string $code): RunStop
    {
        return DB::transaction(function () use ($actor, $run, $code) {
            $run = $this->open($actor, $run);
            $piece = ShipmentPiece::scan($code);
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($piece->shipment_id);
            $piece->refresh();
            $stop = RunStop::query()->where('open_shipment', $shipment->id)->where('run_id', $run->id)->where('kind', '!=', 'pickup')->lockForUpdate()->first()
                ?? throw new DomainRuleViolation(__(':code is not on this run.', ['code' => $piece->barcode]));

            if ($this->isWith($piece, $run)) {
                throw new DomainRuleViolation(__(':code is already scanned.', ['code' => $piece->barcode]));
            }

            if ($piece->holder_type !== 'branch' || (int) $piece->holder_id !== $run->branch_id) {
                throw new DomainRuleViolation(__(':code is not at this branch. Scan it in first.', ['code' => $piece->barcode]));
            }

            $this->custody->give($shipment, Holder::person($run->rider->user), 'run', $actor, collect([$piece]), ['note' => $run->number]);

            if (! $this->waitsFor($shipment, $run)) {
                $stop->update(['status' => 'loaded', 'loaded_at' => Moment::now()]);

                if ($run->status === 'started') {
                    $this->dispatcher->sendOut($stop->setRelation('shipment', $shipment), $run, $actor);
                }
            }

            OperationsChanged::announce('runs');

            return $stop->setRelation('shipment', $shipment);
        }, attempts: 3);
    }

    /**
     * One piece goes from the sender to the rider. Another booked parcel of the same sender may join.
     *
     * @param  array{0: string, 1: string}|null  $position
     */
    public function collect(User $actor, RunStop $stop, string $code, ?array $position = null): RunStop
    {
        return DB::transaction(function () use ($actor, $stop, $code, $position) {
            [$stop, $run] = $this->stop($actor, $stop, 'pickup');
            $piece = ShipmentPiece::scan($code);
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($piece->shipment_id);
            $piece->refresh();

            if ($this->isWith($piece, $run)) {
                throw new DomainRuleViolation(__(':code is already scanned.', ['code' => $piece->barcode]));
            }

            $target = $stop->shipment_id === $shipment->id ? $stop : RunStop::query()->where('open_shipment', $shipment->id)->where('run_id', $run->id)->where('kind', 'pickup')->lockForUpdate()->first();

            if ($target === null) {
                $sender = $stop->request->merchant_id ?? $stop->shipment?->merchant_id;

                if ($sender === null || $shipment->merchant_id !== $sender || ! in_array($shipment->category, [StatusCategory::Booked, StatusCategory::Pickup], true) || $shipment->openStop()->exists() || $piece->holder_type !== 'sender') {
                    throw new DomainRuleViolation(__(':code does not belong to this pickup.', ['code' => $piece->barcode]));
                }

                $target = RunStop::create(['run_id' => $run->id, 'kind' => 'pickup', 'shipment_id' => $shipment->id, 'shipment_request_id' => $stop->shipment_request_id, 'sequence' => $stop->sequence]);
            }

            $this->custody->give($shipment, Holder::person($run->rider->user), 'run', $actor, collect([$piece]), ['note' => $run->number, 'position' => $position]);

            if (! $this->waitsFor($shipment, $run)) {
                $this->machine->reach($shipment, ['picked_up'], $actor, [
                    'operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "picked:{$target->ulid}")->toString(), 'holder' => Holder::person($run->rider->user), 'position' => $position, 'cause' => 'run',
                ], ['pickup_requested', 'pickup_assigned']);
                $this->close($target, $run, $actor, 'done', ['operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "attempt:{$target->ulid}")->toString(), 'position' => $position]);
                $this->settleRequest($target);
                $this->money->earn($run->rider, $shipment, 'pickup');
            }

            OperationsChanged::announce('runs');

            return $target->setRelation('shipment', $shipment);
        }, attempts: 3);
    }

    /**
     * Parcels that are not booked yet: only their number is known, the branch books them.
     *
     * @param  array<string, mixed>  $data
     */
    public function collectUnbooked(User $actor, RunStop $stop, int $parcels, array $data): void
    {
        DB::transaction(function () use ($actor, $stop, $parcels, $data) {
            if (DeliveryAttempt::query()->where('operation_id', $data['operation_id'])->exists()) {
                return;
            }

            [$stop, $run] = $this->stop($actor, $stop, 'pickup');

            if ($stop->shipment_id !== null) {
                throw new DomainRuleViolation(__('Scan the parcels of this pickup.'));
            }

            $this->close($stop, $run, $actor, 'done', [...$data, 'parcels' => $parcels]);
            $this->settleRequest($stop);
            OperationsChanged::announce('runs');
        }, attempts: 3);
    }

    /** @param  array<string, mixed>  $data  see DeliveryRecorder */
    public function deliver(User $actor, RunStop $stop, array $data): ProofOfDelivery
    {
        $done = DeliveryAttempt::query()->with('proof')->where('operation_id', $data['operation_id'])->where('run_stop_id', $stop->id)->first();

        if ($done?->proof) {
            return $done->proof;
        }

        $run = $stop->run;
        $this->dispatcher->authorize($actor, $run, own: true);

        if ($stop->kind === 'pickup' || $stop->status !== 'loaded' || $run->status !== 'started') {
            throw new DomainRuleViolation(__($run->status === 'started' ? 'This stop is closed or not loaded.' : 'Start the run first.'));
        }

        $proof = $this->recorder->deliver($stop->shipment, $actor, $data, $stop);
        RiderManager::seen($run->rider, $data['position'] ?? null);
        app(Routes::class)->refreshLater($run->id);

        return $proof;
    }

    /** @param  array{operation_id: string, reason: string, note?: ?string, wanted_date?: ?string, wanted_window?: ?string, position?: ?array{0: string, 1: string}}  $data */
    public function fail(User $actor, RunStop $stop, array $data): void
    {
        DB::transaction(function () use ($actor, $stop, $data) {
            if (DeliveryAttempt::query()->where('operation_id', $data['operation_id'])->exists()) {
                return;
            }

            [$stop, $run] = $this->stop($actor, $stop);
            [$label, $then] = DeliveryAttempt::REASONS[$stop->kind][$data['reason']] ?? throw new DomainRuleViolation(__('Choose a reason from the list.'));

            if ($data['reason'] === 'other_day' && blank($data['wanted_date'] ?? null)) {
                throw new DomainRuleViolation(__('Choose the day the receiver wants.'));
            }

            $shipment = $stop->shipment_id ? Shipment::query()->lockForUpdate()->findOrFail($stop->shipment_id) : null;

            if ($stop->kind === 'pickup' && $shipment && ShipmentPiece::query()->where('shipment_id', $shipment->id)->where('holder_type', 'person')->exists()) {
                throw new DomainRuleViolation(__('You have some pieces of this shipment already. Scan the others too, or give them back at the branch.'));
            }

            if ($stop->kind !== 'pickup' && $stop->status !== 'loaded') {
                throw new DomainRuleViolation(__('This stop is closed or not loaded.'));
            }

            $this->close($stop, $run, $actor, 'failed', $data);
            $step = ['operation_id' => Uuid::uuid5($data['operation_id'], 'status')->toString(), 'remarks' => mb_substr(__($label).(($data['note'] ?? null) ? ": {$data['note']}" : ''), 0, 500), 'position' => $data['position'] ?? null];

            if ($shipment && $stop->kind === 'pickup') {
                $this->machine->reach($shipment, ['pickup_requested'], $actor, $step);
            } elseif ($shipment && $stop->kind === 'delivery') {
                $tries = DeliveryAttempt::query()->where('shipment_id', $shipment->id)->where('kind', 'delivery')->where('outcome', 'failed')->count();
                $this->machine->reach($shipment, [match (true) {
                    $then === 'damaged' => 'damaged',
                    $then === 'failed' || $tries >= DeliverySettings::current()->max_attempts => 'delivery_failed',
                    default => 'delivery_attempted',
                }], $actor, $step);
                $shipment->update(['delivery_date' => $data['wanted_date'] ?? null, 'delivery_window' => $data['wanted_window'] ?? null]);
            }

            OperationsChanged::announce('runs');
        }, attempts: 3);
    }

    /** The rider brings a piece to a branch. Called by the scan desk, which has checked the branch and locked the shipment. */
    public function handBack(Shipment $shipment, ShipmentPiece $piece, Branch $branch, User $actor): void
    {
        $this->custody->give($shipment, Holder::branch($branch), 'scan', $actor, collect([$piece]));
        $stop = RunStop::query()->with('run')->where('open_shipment', $shipment->id)->where('status', 'loaded')->lockForUpdate()->first();

        // Brought back without a visit: the stop ends without counting as an attempt.
        if ($stop && ! ShipmentPiece::query()->where('shipment_id', $shipment->id)->where('holder_type', 'person')->exists()) {
            $stop->update(['status' => 'dropped', 'closed_at' => now(), 'note' => __('Brought back without a visit')]);
            app(Routes::class)->refreshLater($stop->run_id);
        } elseif (! $stop) {
            // Only some pieces had been loaded.
            RunStop::query()->where('open_shipment', $shipment->id)->where('status', 'assigned')->where('kind', '!=', 'pickup')
                ->whereNotExists(fn ($q) => $q->from('shipment_pieces')->where('shipment_id', $shipment->id)->where('holder_type', 'person'))->update(['status' => 'dropped', 'closed_at' => now()]);
        }
    }

    /** @return array{0: RunStop, 1: Run} */
    private function stop(User $actor, RunStop $stop, ?string $kind = null): array
    {
        $run = $this->open($actor, $stop->run);
        $locked = RunStop::query()->with('shipment', 'request')->lockForUpdate()->findOrFail($stop->id);

        if ($run->status !== 'started') {
            throw new DomainRuleViolation(__('Start the run first.'));
        }

        if (! $locked->isOpen() || ($kind !== null && $locked->kind !== $kind)) {
            throw new DomainRuleViolation(__('This stop already has a result.'));
        }

        return [$locked, $run];
    }

    private function open(User $actor, Run $run): Run
    {
        $locked = Run::query()->with('rider.user', 'branch')->lockForUpdate()->findOrFail($run->id);
        $this->dispatcher->authorize($actor, $locked, own: true);

        return $locked->isOpen() ? $locked : throw new DomainRuleViolation(__('This run is finished.'));
    }

    private function isWith(ShipmentPiece $piece, Run $run): bool
    {
        return $piece->holder_type === 'person' && (int) $piece->holder_id === $run->rider->user_id;
    }

    private function waitsFor(Shipment $shipment, Run $run): bool
    {
        return ShipmentPiece::query()->where('shipment_id', $shipment->id)->where('holder_type', '!=', 'lost')
            ->whereNot(fn ($q) => $q->where('holder_type', 'person')->where('holder_id', $run->rider->user_id))->exists();
    }

    /** @param  array<string, mixed>  $data */
    private function close(RunStop $stop, Run $run, User $actor, string $status, array $data): void
    {
        DeliveryAttempt::create([
            'shipment_id' => $stop->shipment_id, 'run_stop_id' => $stop->id, 'rider_id' => $run->rider_id, 'user_id' => $actor->id, 'kind' => $stop->kind, 'outcome' => $status,
            'reason' => $data['reason'] ?? null, 'note' => $data['note'] ?? null, 'wanted_date' => $data['wanted_date'] ?? null, 'wanted_window' => $data['wanted_window'] ?? null,
            'parcels' => $data['parcels'] ?? null, 'latitude' => $data['position'][0] ?? null, 'longitude' => $data['position'][1] ?? null, 'operation_id' => $data['operation_id'], 'occurred_at' => Moment::now(),
        ]);
        $stop->update(['status' => $status, 'closed_at' => Moment::now()]);
        RiderManager::seen($run->rider, $data['position'] ?? null);
        app(Routes::class)->refreshLater($run->id);
    }

    /** A merchant's pickup request ends when nothing of it is open any more. */
    private function settleRequest(RunStop $stop): void
    {
        if ($stop->shipment_request_id !== null && RunStop::query()->where('shipment_request_id', $stop->shipment_request_id)->whereIn('status', ['assigned', 'loaded'])->doesntExist()) {
            ShipmentRequest::query()->whereKey($stop->shipment_request_id)->where('status', 'accepted')->update(['status' => 'done']);
        }
    }
}
