<?php

namespace App\Modules\Hub;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Dispatch\RunWork;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Custody;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use Illuminate\Support\Facades\DB;

/** Parcels that come in one by one: from riders, from senders at the counter, or from transport without a manifest. */
class ScanDesk
{
    public function __construct(private readonly Custody $custody, private readonly Movement $movement, private readonly RunWork $runs) {}

    public function receive(User $actor, Branch $branch, string $code, string $operation): ShipmentPiece
    {
        return DB::transaction(function () use ($actor, $branch, $code, $operation) {
            $piece = ShipmentPiece::scan($code);
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($piece->shipment_id);
            $piece->refresh();

            if ($shipment->isClosed()) {
                throw new DomainRuleViolation(__(':code is closed. Correct its status first.', ['code' => $piece->barcode]));
            }

            if ($piece->isAt($branch)) {
                throw new DomainRuleViolation(__(':code is already here.', ['code' => $piece->barcode]));
            }

            match ($piece->holder_type) {
                'person' => $this->runs->handBack($shipment, $piece, $branch, $actor),
                'branch' => throw new DomainRuleViolation(__(':code belongs to the stock of :branch. It must come with a manifest from there.', ['code' => $piece->barcode, 'branch' => Branch::query()->find($piece->holder_id)?->title()])),
                'lost' => throw new DomainRuleViolation(__(':code was recorded as lost. Correct the shipment first.', ['code' => $piece->barcode])),
                'manifest', 'carrier' => Engagements::assertFree($shipment),
                default => $this->fromOutside($shipment, $piece, $branch, $actor),
            };
            $this->movement->arrived($shipment->refresh(), $branch, $actor, $operation);
            OperationsChanged::announce('hub');

            return $piece->refresh()->load('shipment');
        }, attempts: 3);
    }

    private function fromOutside(Shipment $shipment, ShipmentPiece $piece, Branch $branch, User $actor): void
    {
        Engagements::assertFree($shipment);
        $this->custody->give($shipment, Holder::branch($branch), 'scan', $actor, collect([$piece]));
    }
}
