<?php

namespace App\Modules\Hub;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;

/** Brings the status of a shipment in line with where its pieces are. The status follows the last piece. */
class Movement
{
    private const VIA = ['sorting', 'bagged', 'dispatched_origin', 'in_transit', 'received_hub'];

    public function __construct(private readonly StatusMachine $machine) {}

    /** Pieces have left a branch. */
    public function left(Shipment $shipment, Branch $from, Holder $with, User $user, string $operation, string $note): void
    {
        if ($shipment->pieces()->where('holder_type', 'branch')->exists()) {
            return;
        }

        $targets = match (true) {
            $shipment->category === StatusCategory::Returning => ['returning'],
            $from->id === $shipment->origin_branch_id => ['dispatched_origin', 'in_transit'],
            default => ['in_transit', 'dispatched_origin'],
        };
        $this->machine->reach($shipment, $targets, $user, ['operation_id' => $operation, 'branch' => $from, 'remarks' => $note, 'cause' => 'manifest', 'holder' => $with], [...self::VIA, 'return_initiated']);
        $shipment->refresh()->update(['current_branch_id' => null]);
    }

    /** Pieces have arrived at a branch. */
    public function arrived(Shipment $shipment, Branch $at, User $user, string $operation, ?string $note = null): void
    {
        $live = $shipment->pieces()->where('holder_type', '!=', 'lost')->get();

        if ($live->isEmpty()) {
            $this->machine->reach($shipment, ['lost'], $user, ['operation_id' => $operation, 'branch' => $at, 'remarks' => $note], self::VIA);

            return;
        }

        if ($live->contains(fn ($piece) => ! $piece->isAt($at))) {
            return;
        }

        $target = match (true) {
            // Where it is changes; how it stands does not.
            in_array($shipment->category, [StatusCategory::Returning, StatusCategory::Failed, StatusCategory::Held, StatusCategory::Damaged], true) => null,
            in_array($shipment->category, [StatusCategory::Booked, StatusCategory::Pickup], true) => 'received_origin',
            $shipment->category === StatusCategory::Facility && $shipment->current_branch_id === $at->id => null,
            $at->id === $shipment->destination_branch_id || $shipment->destination_branch_id === null && $shipment->category === StatusCategory::OutForDelivery => 'received_destination',
            default => 'received_hub',
        };

        if ($target === 'received_origin' && $at->id !== $shipment->origin_branch_id) {
            throw new DomainRuleViolation(__('The origin of this shipment is :branch. Bring it there first.', ['branch' => $shipment->origin->title()]));
        }

        if ($target !== null) {
            $this->machine->reach($shipment, [$target], $user, ['operation_id' => $operation, 'branch' => $at, 'remarks' => $note, 'cause' => 'scan'], self::VIA);
        }

        $shipment->refresh()->update(['current_branch_id' => $at->id]);
    }
}
