<?php

namespace App\Modules\Hub;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Hub\Models\Bag;
use App\Modules\Hub\Models\BagEvent;
use App\Modules\Hub\Models\BagItem;
use App\Modules\Hub\Models\ManifestItem;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Custody;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Shipments\TrackingNumbers;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Bags: filled at one branch, sealed, and opened at another. A sealed bag changes only after a recorded reopening. */
class Bags
{
    public function __construct(
        private readonly BranchAccess $access,
        private readonly TrackingNumbers $numbers,
        private readonly StatusMachine $machine,
        private readonly Custody $custody,
        private readonly Movement $movement,
        private readonly TenantContext $context,
    ) {}

    public function start(User $actor, Branch $from, Branch $to, string $kind): Bag
    {
        if ($from->is($to)) {
            throw new DomainRuleViolation(__('A bag goes to another branch.'));
        }

        $this->assertAt($actor, $from->id);

        return DB::transaction(function () use ($actor, $from, $to, $kind) {
            $bag = Bag::create([
                'number' => TrackingNumbers::format('BAG{YY}{SEQ:6}', $this->numbers->reserve('bag', 1), '', now($this->context->tenantOrFail()->timezone)),
                'kind' => $kind, 'origin_branch_id' => $from->id, 'destination_branch_id' => $to->id, 'user_id' => $actor->id,
            ]);
            self::log($bag, 'opened', $actor, $from->id);

            return $bag;
        });
    }

    public function add(User $actor, Bag $bag, string $code): ShipmentPiece
    {
        return DB::transaction(function () use ($actor, $bag, $code) {
            $locked = $this->lock($bag);
            $this->assertAt($actor, $locked->origin_branch_id);
            $this->assertOpen($locked);
            $piece = ShipmentPiece::scan($code);
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($piece->shipment_id);
            $piece->refresh();
            $this->assertFits($piece, $shipment, $locked->origin, $locked->destination, $locked->kind);

            if ($other = BagItem::query()->with('bag')->where('open_piece', $piece->id)->first()) {
                throw new DomainRuleViolation($other->bag_id === $locked->id ? __(':code is already scanned.', ['code' => $piece->barcode]) : __(':code is in the bag :bag.', ['code' => $piece->barcode, 'bag' => $other->bag->number]));
            }

            self::assertNotOnManifest($piece);
            BagItem::create(['bag_id' => $locked->id, 'piece_id' => $piece->id, 'added_at' => now()]);
            $loose = ShipmentPiece::query()->where('shipment_id', $shipment->id)->where('holder_type', 'branch')->whereNotIn('id', BagItem::query()->whereNull('removed_at')->select('piece_id'))->exists();

            // Bagged when the last piece is in a bag. Returns keep their own status.
            if (! $loose && $shipment->category === StatusCategory::Facility && $this->machine->canReach($shipment, ['bagged'], ['sorting'])) {
                $this->machine->reach($shipment, ['bagged'], $actor, ['operation_id' => Uuid::uuid4()->toString(), 'branch' => $locked->origin, 'remarks' => $locked->number], ['sorting']);
            }

            OperationsChanged::announce('hub');

            return $piece->setRelation('shipment', $shipment);
        }, attempts: 3);
    }

    public function remove(User $actor, Bag $bag, BagItem $item): void
    {
        DB::transaction(function () use ($actor, $bag, $item) {
            $locked = $this->lock($bag);
            $this->assertAt($actor, $locked->origin_branch_id);
            $this->assertOpen($locked);
            $piece = $item->piece;
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($piece->shipment_id);
            BagItem::query()->whereKey($item->id)->where('bag_id', $locked->id)->whereNull('removed_at')->update(['removed_at' => now()]);
            self::log($locked, 'removed', $actor, $locked->origin_branch_id, $piece->barcode);

            if ($shipment->status === 'bagged') {
                $this->machine->reach($shipment, ['sorting'], $actor, ['operation_id' => Uuid::uuid4()->toString(), 'branch' => $locked->origin, 'remarks' => $locked->number]);
            }

            OperationsChanged::announce('hub');
        }, attempts: 3);
    }

    public function seal(User $actor, Bag $bag, string $seal): void
    {
        DB::transaction(function () use ($actor, $bag, $seal) {
            $locked = $this->lock($bag);
            $this->assertAt($actor, $locked->origin_branch_id);
            $this->assertOpen($locked);

            if ($locked->contents()->doesntExist()) {
                throw new DomainRuleViolation(__('The bag is empty.'));
            }

            if (Bag::query()->where('seal_no', $seal)->whereIn('status', ['sealed', 'travelling', 'arrived'])->exists()) {
                throw new DomainRuleViolation(__('This seal number is on another bag.'));
            }

            $locked->update(['status' => 'sealed', 'seal_no' => $seal]);
            self::log($locked, 'sealed', $actor, $locked->origin_branch_id, $seal);
            OperationsChanged::announce('hub');
        });
    }

    public function reopen(User $actor, Bag $bag, string $reason): void
    {
        DB::transaction(function () use ($actor, $bag, $reason) {
            $locked = $this->lock($bag);
            $this->assertAt($actor, $locked->origin_branch_id);

            if ($locked->status !== 'sealed') {
                throw new DomainRuleViolation(__('Only a sealed bag that has not left can be opened again.'));
            }

            if (ManifestItem::query()->where('bag_id', $locked->id)->whereHas('manifest', fn ($q) => $q->where('status', 'draft'))->exists()) {
                throw new DomainRuleViolation(__('Take the bag off its manifest first.'));
            }

            self::log($locked, 'reopened', $actor, $locked->origin_branch_id, trim("{$reason} ({$locked->seal_no})"));
            $locked->update(['status' => 'open', 'seal_no' => null]);
            OperationsChanged::announce('hub');
        });
    }

    /**
     * Empties an arrived bag. Every piece is in stock again, except those that were not inside.
     *
     * @param  list<string>  $absent  barcodes that were listed but not found
     */
    public function empty(User $actor, Bag $bag, array $absent = [], ?string $note = null): void
    {
        DB::transaction(function () use ($actor, $bag, $absent, $note) {
            $locked = $this->lock($bag);
            $this->assertAt($actor, $locked->destination_branch_id);

            if ($locked->status !== 'arrived') {
                throw new DomainRuleViolation(__('This bag has not arrived yet.'));
            }

            if ($absent !== [] && ! $actor->hasPermission('hub.settle')) {
                throw new DomainRuleViolation(__('You need the permission "Settle differences" to record a parcel as missing.'));
            }

            if ($absent !== [] && blank($note)) {
                throw new DomainRuleViolation(__('Describe what happened to the missing parcels.'));
            }

            $missing = $locked->contents()->with('piece')->get()->pluck('piece')->whereIn('barcode', $absent);
            $locked->contents()->update(['removed_at' => now()]);

            foreach ($missing->groupBy('shipment_id') as $shipmentId => $pieces) {
                $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipmentId);
                $this->custody->give($shipment, Holder::lost(), 'bag', $actor, $pieces->toBase(), ['note' => $note]);
                $this->movement->arrived($shipment, $locked->destination, $actor, Uuid::uuid4()->toString(), $note);
            }

            $locked->update(['status' => 'emptied', 'closed_at' => now()]);
            self::log($locked, 'emptied', $actor, $locked->destination_branch_id, $absent === [] ? null : __('Not inside: :numbers. :note', ['numbers' => implode(', ', $absent), 'note' => $note]));
            OperationsChanged::announce('hub');
        }, attempts: 3);
    }

    /** Rules a parcel must meet to travel from one branch to another, in a bag or loose. */
    public function assertFits(ShipmentPiece $piece, Shipment $shipment, Branch $from, Branch $to, string $kind): void
    {
        if ($carrier = Engagements::carrier($shipment)) {
            throw new DomainRuleViolation(__(':code is given to :carrier. Cancel it there first.', ['code' => $piece->barcode, 'carrier' => $carrier]));
        }

        $code = ['code' => $piece->barcode];

        if (! $piece->isAt($from)) {
            throw new DomainRuleViolation(__(':code is not in the stock of :branch. Scan it in first.', [...$code, 'branch' => $from->name]));
        }

        $returns = $shipment->category === StatusCategory::Returning;

        if (! $returns && $shipment->category !== StatusCategory::Facility) {
            throw new DomainRuleViolation(__(':code has the status ":status" and cannot travel on.', [...$code, 'status' => $this->machine->statuses()[$shipment->status]->label ?? $shipment->status]));
        }

        if ($returns !== ($kind === 'return')) {
            throw new DomainRuleViolation(__($returns ? ':code is a return. Put it on a return bag or manifest.' : ':code is not a return.', $code));
        }

        if ($returns ? $shipment->origin_branch_id === $from->id : $shipment->destination_branch_id === $from->id) {
            throw new DomainRuleViolation(__(':code has reached its branch and need not travel on.', $code));
        }

        if ($from->is($to)) {
            throw new DomainRuleViolation(__('Choose another branch.'));
        }

        $stop = DB::table('run_stops as s')->join('runs as r', 'r.id', '=', 's.run_id')->where('s.open_shipment', $shipment->id)->value('r.number');

        if ($stop !== null) {
            throw new DomainRuleViolation(__(':code is on the run :run.', [...$code, 'run' => $stop]));
        }
    }

    public static function assertNotOnManifest(ShipmentPiece $piece): void
    {
        $number = ManifestItem::query()->where('open_piece', $piece->id)->with('manifest')->first()?->manifest->number;

        if ($number !== null) {
            throw new DomainRuleViolation(__(':code is on the manifest :number.', ['code' => $piece->barcode, 'number' => $number]));
        }
    }

    public static function log(Bag $bag, string $kind, User $actor, ?int $branchId, ?string $note = null): void
    {
        BagEvent::create(['bag_id' => $bag->id, 'kind' => $kind, 'branch_id' => $branchId, 'user_id' => $actor->id, 'note' => $note === null ? null : mb_substr($note, 0, 500), 'occurred_at' => now()]);
    }

    private function lock(Bag $bag): Bag
    {
        return Bag::query()->with('origin', 'destination')->lockForUpdate()->findOrFail($bag->id);
    }

    private function assertOpen(Bag $bag): void
    {
        if ($bag->status !== 'open') {
            throw new DomainRuleViolation(__('This bag is sealed. Open it again first, with a reason.'));
        }
    }

    private function assertAt(User $actor, int $branchId): void
    {
        if (! $this->access->sees($actor, $branchId)) {
            throw new DomainRuleViolation(__('This bag is not at a branch you work with.'));
        }
    }
}
