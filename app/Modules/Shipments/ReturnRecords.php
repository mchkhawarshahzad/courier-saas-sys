<?php

namespace App\Modules\Shipments;

use App\Core\Money\Money;
use App\Modules\Identity\Models\User;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Returns\Returns;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;

/** Every parcel that goes back has a return record, also when staff only change its status. */
class ReturnRecords
{
    public function __construct(private readonly TrackingNumbers $numbers, private readonly TenantContext $context) {}

    /** @param  array{remarks?: ?string, received_by?: ?string}  $details */
    public function follow(Shipment $shipment, StatusCategory $category, User $user, array $details): void
    {
        if ($category->isClosed() && in_array($shipment->relation, ['reverse', 'exchange'], true)) {
            Returns::settleLinked($shipment, $details['received_by'] ?? null);
        }

        if ($category !== StatusCategory::Returning && $category !== StatusCategory::Returned) {
            return;
        }

        $return = ShipmentReturn::query()->where('open_shipment', $shipment->id)->where('kind', '!=', 'reverse')->first();
        $return ??= ShipmentReturn::create([
            'number' => $this->number(), 'shipment_id' => $shipment->id, 'kind' => 'origin', 'reason' => 'other', 'note' => $details['remarks'] ?? null,
            'status' => 'authorised', 'requested_by' => $user->id, 'decided_by' => $user->id, 'decided_at' => now(), 'currency' => $shipment->currency, 'charge' => Money::zero($shipment->currency)->amount(),
        ]);

        // Sending it back is the decision, even when somebody only asked for it before.
        if ($return->status === 'requested') {
            $return->update(['status' => 'authorised', 'decided_by' => $user->id, 'decided_at' => now()]);
        }

        if ($category === StatusCategory::Returned) {
            $return->update(['status' => 'completed', 'completed_at' => now(), 'handed_to' => $return->handed_to ?? $details['received_by'] ?? null]);
        }
    }

    public function reopened(Shipment $shipment): void
    {
        if ($shipment->category === StatusCategory::Returning) {
            ShipmentReturn::query()->where('shipment_id', $shipment->id)->where('status', 'completed')->latest('id')->first()
                ?->update(['status' => 'authorised', 'completed_at' => null, 'handed_to' => null, 'merchant_answer' => null, 'merchant_note' => null, 'merchant_answered_at' => null]);
        }
    }

    public function number(): string
    {
        return TrackingNumbers::format('RET{YY}{SEQ:6}', $this->numbers->reserve('return', 1), '', now($this->context->tenantOrFail()->timezone));
    }
}
