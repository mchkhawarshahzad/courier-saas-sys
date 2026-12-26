<?php

namespace App\Modules\Hub;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Hub\Models\Bag;
use App\Modules\Hub\Models\BagItem;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Hub\Models\ManifestItem;
use App\Modules\Hub\Models\Trip;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Custody;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Shipments\TrackingNumbers;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Lists of what travels from one branch to another: made, dispatched, received and reconciled. */
class Manifests
{
    public function __construct(
        private readonly BranchAccess $access,
        private readonly TrackingNumbers $numbers,
        private readonly Bags $bags,
        private readonly Custody $custody,
        private readonly Movement $movement,
        private readonly StatusMachine $machine,
        private readonly Trips $trips,
        private readonly TenantStorage $storage,
        private readonly TenantContext $context,
    ) {}

    public function start(User $actor, Branch $from, Branch $to, string $kind, ?Trip $trip = null): Manifest
    {
        $this->assertAt($actor, $from->id);

        if ($from->is($to)) {
            throw new DomainRuleViolation(__('A manifest goes to another branch.'));
        }

        return DB::transaction(function () use ($actor, $from, $to, $kind, $trip) {
            $manifest = Manifest::create([
                'number' => TrackingNumbers::format('MAN{YY}{SEQ:6}', $this->numbers->reserve('manifest', 1), '', now($this->context->tenantOrFail()->timezone)),
                'kind' => $kind, 'from_branch_id' => $from->id, 'to_branch_id' => $to->id, 'created_by' => $actor->id,
            ]);

            if ($trip) {
                $this->putOn($manifest, $trip);
            }

            return $manifest;
        });
    }

    public function putOn(Manifest $manifest, Trip $trip): void
    {
        $stops = $trip->stops()->get()->keyBy('branch_id');
        $from = $stops->get($manifest->from_branch_id);
        $to = $stops->get($manifest->to_branch_id);

        if (! $from || ! $to || $from->sequence >= $to->sequence) {
            throw new DomainRuleViolation(__('This trip does not go from :from to :to.', ['from' => $manifest->from->name, 'to' => $manifest->to->name]));
        }

        if ($from->departed_at !== null || in_array($trip->status, ['finished', 'cancelled'], true)) {
            throw new DomainRuleViolation(__('This trip has already left :branch.', ['branch' => $manifest->from->name]));
        }

        $manifest->update(['trip_id' => $trip->id]);
    }

    /** A sealed bag with everything in it, or one loose piece. Returns how many pieces were added. */
    public function add(User $actor, Manifest $manifest, string $code): int
    {
        return DB::transaction(function () use ($actor, $manifest, $code) {
            $locked = $this->draft($actor, $manifest);
            $bag = Bag::query()->where('number', strtoupper(trim($code)))->lockForUpdate()->first();
            $pieces = $bag ? $this->fromBag($bag, $locked) : collect([ShipmentPiece::scan($code)]);

            foreach ($pieces as $piece) {
                $shipment = Shipment::query()->lockForUpdate()->findOrFail($piece->shipment_id);
                $piece->refresh();
                $this->bags->assertFits($piece, $shipment, $locked->from, $locked->to, $locked->kind);
                $there = ManifestItem::query()->where('manifest_id', $locked->id)->where('piece_id', $piece->id)->exists();

                if ($there) {
                    throw new DomainRuleViolation(__(':code is already scanned.', ['code' => $piece->barcode]));
                }

                Bags::assertNotOnManifest($piece);

                if (! $bag && ($in = BagItem::query()->with('bag')->where('open_piece', $piece->id)->first())) {
                    throw new DomainRuleViolation(__(':code is in the bag :bag. Scan the bag.', ['code' => $piece->barcode, 'bag' => $in->bag->number]));
                }

                ManifestItem::create(['manifest_id' => $locked->id, 'piece_id' => $piece->id, 'bag_id' => $bag?->id]);
            }

            OperationsChanged::announce('hub');

            return $pieces->count();
        }, attempts: 3);
    }

    /** Takes off a piece, or the whole bag it is in. */
    public function remove(User $actor, Manifest $manifest, ManifestItem $item): void
    {
        DB::transaction(function () use ($actor, $manifest, $item) {
            $locked = $this->draft($actor, $manifest);
            ManifestItem::query()->where('manifest_id', $locked->id)->when($item->bag_id, fn ($q, $bag) => $q->where('bag_id', $bag), fn ($q) => $q->whereKey($item->id))->delete();
            OperationsChanged::announce('hub');
        });
    }

    public function discard(User $actor, Manifest $manifest): void
    {
        DB::transaction(function () use ($actor, $manifest) {
            $locked = $this->draft($actor, $manifest);

            if ($locked->items()->exists()) {
                throw new DomainRuleViolation(__('Take the parcels off this manifest first.'));
            }

            $locked->delete();
        });
    }

    /** Sends one manifest now. The vehicle leaves its branch with everything planned for it. */
    public function dispatch(User $actor, Manifest $manifest): void
    {
        DB::transaction(function () use ($actor, $manifest) {
            $locked = $this->draft($actor, $manifest);
            $trip = $locked->trip ?? throw new DomainRuleViolation(__('Choose the trip with its vehicle and driver first.'));
            $this->assertNotEmpty($locked);
            $this->trips->depart($actor, $trip, $trip->stops()->where('branch_id', $locked->from_branch_id)->firstOrFail(), $this);
        }, attempts: 3);
    }

    /** Called when its trip leaves. */
    public function send(User $actor, Manifest $manifest): void
    {
        $locked = $this->draft($actor, $manifest);
        $this->assertNotEmpty($locked);
        $now = now();
        $locked->update(['status' => 'dispatched', 'dispatched_at' => $now, 'dispatched_by' => $actor->id]);
        $items = $locked->items()->with('piece')->get();

        foreach (Bag::query()->whereIn('id', $items->pluck('bag_id')->filter()->unique())->lockForUpdate()->get() as $bag) {
            $bag->update(['status' => 'travelling']);
            Bags::log($bag, 'dispatched', $actor, $locked->from_branch_id, $locked->number);
        }

        foreach ($items->pluck('piece')->groupBy('shipment_id')->sortKeys() as $shipmentId => $pieces) {
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipmentId);
            $holder = Holder::manifest($locked);
            $this->custody->give($shipment, $holder, 'manifest', $actor, $pieces->toBase());
            $this->movement->left($shipment, $locked->from, $holder, $actor, $this->operation($locked, 'left', $shipment), $locked->number);
        }
    }

    /**
     * One scan at the destination: a piece, or an intact bag with everything in it.
     *
     * @param  array{seal?: string, damaged?: bool, note?: ?string, photo?: ?UploadedFile}  $details  seal is "ok" or "broken" and counts for bags
     * @return array{result: string, count: int}
     */
    public function receive(User $actor, Manifest $manifest, string $code, array $details = []): array
    {
        return DB::transaction(function () use ($actor, $manifest, $code, $details) {
            $locked = $this->receiving($actor, $manifest);
            $bag = Bag::query()->where('number', strtoupper(trim($code)))->lockForUpdate()->first();

            if ($bag) {
                return $this->receiveBag($actor, $locked, $bag, ($details['seal'] ?? 'ok') === 'broken');
            }

            $piece = ShipmentPiece::scan($code);
            $item = ManifestItem::query()->where('manifest_id', $locked->id)->where('piece_id', $piece->id)->lockForUpdate()->first();

            if ($item && $item->scanned_at !== null) {
                throw new DomainRuleViolation(__(':code is already scanned.', ['code' => $piece->barcode]));
            }

            $damaged = (bool) ($details['damaged'] ?? false);

            if ($damaged && blank($details['note'] ?? null)) {
                throw new DomainRuleViolation(__('Describe the damage.'));
            }

            if ($item && $item->bag?->status === 'travelling') {
                throw new DomainRuleViolation(__(':code is in the bag :bag. Scan the bag first.', ['code' => $piece->barcode, 'bag' => $item->bag->number]));
            }

            $shipment = Shipment::query()->lockForUpdate()->findOrFail($piece->shipment_id);
            $piece->refresh();
            $result = match (true) {
                $item === null => 'extra',
                $damaged => 'damaged',
                default => 'received',
            };

            if ($item === null) {
                $this->acceptExtra($piece, $shipment, $locked);
                $item = new ManifestItem(['manifest_id' => $locked->id, 'piece_id' => $piece->id]);
            }

            $item->fill([
                'result' => $result, 'settlement' => null, 'note' => $details['note'] ?? null, 'scanned_at' => now(),
                'stored_file_id' => isset($details['photo']) ? $this->storage->store($details['photo'], 'damage')->id : null,
            ])->save();
            $this->bringIn($actor, $locked, $shipment, collect([$piece]), $details['note'] ?? null);
            OperationsChanged::announce('hub');

            return ['result' => $result, 'count' => 1];
        }, attempts: 3);
    }

    /** Everything was scanned: what has not turned up is missing. */
    public function finishScan(User $actor, Manifest $manifest): int
    {
        return DB::transaction(function () use ($actor, $manifest) {
            $locked = $this->receiving($actor, $manifest);
            $missing = $locked->items()->where('result', 'pending')->update(['result' => 'missing']);
            $this->closeWhenDone($locked);
            OperationsChanged::announce('hub');

            return $missing;
        });
    }

    public function settle(User $actor, Manifest $manifest, ManifestItem $item, string $how, string $note): void
    {
        DB::transaction(function () use ($actor, $manifest, $item, $how, $note) {
            if (! $actor->hasPermission('hub.settle')) {
                throw new DomainRuleViolation(__('Your role does not allow settling differences.'));
            }

            $locked = $this->receiving($actor, $manifest);
            $row = ManifestItem::query()->with('piece')->where('manifest_id', $locked->id)->lockForUpdate()->findOrFail($item->id);

            if (! $row->isOpen() || ! isset(ManifestItem::SETTLEMENTS[$row->result][$how])) {
                throw new DomainRuleViolation(__('This difference is settled already.'));
            }

            $shipment = Shipment::query()->lockForUpdate()->findOrFail($row->piece->shipment_id);
            $row->update(['settlement' => $how, 'note' => mb_substr(trim(($row->note ? "{$row->note}. " : '').$note), 0, 500), 'settled_by' => $actor->id, 'settled_at' => now()]);
            $operation = $this->operation($locked, "settle:{$row->id}", $shipment);

            if ($how === 'not_sent' || $how === 'lost') {
                BagItem::query()->where('open_piece', $row->piece_id)->update(['removed_at' => now()]);
                $this->custody->give($shipment, $how === 'lost' ? Holder::lost() : Holder::branch($locked->from), 'settlement', $actor, collect([$row->piece]), ['note' => $note]);
                // The rest of the shipment may have waited for this piece.
                $this->movement->arrived($shipment, $how === 'lost' ? $locked->to : $locked->from, $actor, $operation, $note);
            } elseif ($how === 'stop') {
                $this->machine->reach($shipment, ['damaged'], $actor, ['operation_id' => $operation, 'branch' => $locked->to, 'remarks' => $note], ['sorting']);
            }

            $this->closeWhenDone($locked);
            OperationsChanged::announce('hub');
        }, attempts: 3);
    }

    /** @return array{result: string, count: int} */
    private function receiveBag(User $actor, Manifest $manifest, Bag $bag, bool $broken): array
    {
        $items = ManifestItem::query()->with('piece')->where('manifest_id', $manifest->id)->where('bag_id', $bag->id)->where('scanned_at', null)->lockForUpdate()->get();

        if ($items->isEmpty()) {
            throw new DomainRuleViolation(__('The bag :bag is not on this manifest, or is received already.', ['bag' => $bag->number]));
        }

        if ($broken) {
            // Nothing in it can be taken for granted: every piece is scanned by itself.
            $bag->contents()->update(['removed_at' => now()]);
            $bag->update(['status' => 'emptied', 'closed_at' => now()]);
            Bags::log($bag, 'broken', $actor, $manifest->to_branch_id, $manifest->number);

            return ['result' => 'broken', 'count' => $items->count()];
        }

        $bag->update(['status' => 'arrived']);
        Bags::log($bag, 'arrived', $actor, $manifest->to_branch_id, $manifest->number);
        ManifestItem::query()->whereKey($items->modelKeys())->update(['result' => 'received', 'scanned_at' => now()]);

        foreach ($items->pluck('piece')->groupBy('shipment_id')->sortKeys() as $shipmentId => $pieces) {
            $this->bringIn($actor, $manifest, Shipment::query()->lockForUpdate()->findOrFail($shipmentId), $pieces->toBase());
        }

        OperationsChanged::announce('hub');

        return ['result' => 'received', 'count' => $items->count()];
    }

    /** @param  Collection<int, ShipmentPiece>  $pieces */
    private function bringIn(User $actor, Manifest $manifest, Shipment $shipment, $pieces, ?string $note = null): void
    {
        $this->custody->give($shipment, Holder::branch($manifest->to), 'manifest', $actor, $pieces, ['note' => $note]);
        $this->movement->arrived($shipment, $manifest->to, $actor, $this->operation($manifest, 'arrived', $shipment), $manifest->number);
    }

    /** It is here, whatever the lists say. Other lists that wait for it are put right. */
    private function acceptExtra(ShipmentPiece $piece, Shipment $shipment, Manifest $manifest): void
    {
        if ($carrier = Engagements::carrier($shipment)) {
            throw new DomainRuleViolation(__(':code is given to :carrier. Cancel it there first.', ['code' => $piece->barcode, 'carrier' => $carrier]));
        }

        if ($shipment->isClosed() || $piece->holder_type === 'lost') {
            throw new DomainRuleViolation(__(':code is closed or was recorded as lost. Correct the shipment first.', ['code' => $piece->barcode]));
        }

        if ($piece->isAt($manifest->to)) {
            throw new DomainRuleViolation(__(':code is already here.', ['code' => $piece->barcode]));
        }

        if ($piece->holder_type === 'person' || DB::table('run_stops')->where('open_shipment', $shipment->id)->exists()) {
            throw new DomainRuleViolation(__(':code is on a rider\'s run.', ['code' => $piece->barcode]));
        }

        $other = ManifestItem::query()->with('manifest')->where('open_piece', $piece->id)->lockForUpdate()->first();

        if ($other?->manifest->status === 'draft') {
            $other->delete();
        } else {
            $other?->update(['result' => 'missing', 'settlement' => 'elsewhere', 'note' => __('Arrived with :number', ['number' => $manifest->number]), 'settled_at' => now()]);
        }

        BagItem::query()->where('open_piece', $piece->id)->update(['removed_at' => now()]);
    }

    /** @return Collection<int, ShipmentPiece> */
    private function fromBag(Bag $bag, Manifest $manifest)
    {
        if ($bag->status !== 'sealed') {
            throw new DomainRuleViolation(__('Seal the bag :bag first.', ['bag' => $bag->number]));
        }

        if ($bag->kind !== $manifest->kind) {
            throw new DomainRuleViolation(__('Returns and other parcels travel on separate manifests.'));
        }

        return $bag->contents()->with('piece')->get()->pluck('piece')->toBase();
    }

    private function closeWhenDone(Manifest $manifest): void
    {
        $open = $manifest->items()->get()->contains(fn (ManifestItem $i) => $i->isOpen());

        if (! $open && $manifest->status === 'receiving') {
            $manifest->update(['status' => 'closed', 'closed_at' => now()]);
        }
    }

    private function draft(User $actor, Manifest $manifest): Manifest
    {
        $locked = Manifest::query()->with('from', 'to', 'trip')->lockForUpdate()->findOrFail($manifest->id);
        $this->assertAt($actor, $locked->from_branch_id);

        return $locked->status === 'draft' ? $locked : throw new DomainRuleViolation(__('This manifest has left and can no longer be changed.'));
    }

    private function receiving(User $actor, Manifest $manifest): Manifest
    {
        $locked = Manifest::query()->with('from', 'to', 'trip')->lockForUpdate()->findOrFail($manifest->id);
        $this->assertAt($actor, $locked->to_branch_id);

        if (! in_array($locked->status, ['dispatched', 'receiving'], true)) {
            throw new DomainRuleViolation(__($locked->status === 'draft' ? 'This manifest has not left yet.' : 'This manifest is closed.'));
        }

        if ($locked->status === 'dispatched') {
            $stop = $locked->trip?->stops()->where('branch_id', $locked->to_branch_id)->first();

            // The first scan shows that the vehicle is here.
            if ($stop && $stop->arrived_at === null) {
                $this->trips->arrive($actor, $locked->trip, $stop);
            }

            $locked->update(['status' => 'receiving', 'received_at' => now(), 'received_by' => $actor->id]);
        }

        return $locked;
    }

    private function assertNotEmpty(Manifest $manifest): void
    {
        if ($manifest->items()->doesntExist()) {
            throw new DomainRuleViolation(__('The manifest :number is empty.', ['number' => $manifest->number]));
        }
    }

    private function assertAt(User $actor, int $branchId): void
    {
        if (! $this->access->sees($actor, $branchId)) {
            throw new DomainRuleViolation(__('This manifest is not at a branch you work with.'));
        }
    }

    private function operation(Manifest $manifest, string $step, Shipment $shipment): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "manifest:{$manifest->ulid}:{$step}:{$shipment->id}")->toString();
    }
}
