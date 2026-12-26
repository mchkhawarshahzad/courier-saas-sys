<?php

namespace App\Modules\Shipments;

use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Booking with the parcel already on the counter: booked and received at the origin branch in one go. */
class CounterDesk
{
    public function __construct(private readonly ShipmentBooker $booker, private readonly StatusMachine $machine) {}

    /** @param  array<string, mixed>  $input */
    public function accept(array $input, User $actor, string $operationId): Shipment
    {
        return DB::transaction(function () use ($input, $actor, $operationId) {
            $shipment = $this->booker->book([...$input, 'pickup_date' => null, 'pickup_window' => null], $actor, 'counter', $operationId);
            $this->machine->receiveAtCounter($shipment, $actor, Uuid::uuid5(Uuid::NAMESPACE_URL, "counter:{$operationId}")->toString());

            return $shipment;
        }, attempts: 3);
    }
}
