<?php

namespace App\Modules\Shipments;

use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;

/** Who has a piece: the sender, a person, a branch, a manifest on the road, another carrier, the receiver, or nobody. */
final readonly class Holder
{
    public const LABELS = ['sender' => 'Sender', 'person' => 'Person', 'branch' => 'Branch', 'manifest' => 'Manifest', 'transit' => 'On the way', 'carrier' => 'Carrier', 'receiver' => 'Receiver', 'lost' => 'Lost'];

    private function __construct(public string $type, public ?int $id, public string $name) {}

    public static function sender(Shipment $shipment): self
    {
        return new self('sender', null, $shipment->sender_name);
    }

    public static function receiver(Shipment $shipment, ?string $name = null): self
    {
        return new self('receiver', null, $name ?? $shipment->receiver_name);
    }

    public static function person(User $user): self
    {
        return new self('person', $user->id, $user->name);
    }

    public static function branch(Branch $branch): self
    {
        return new self('branch', $branch->id, $branch->name);
    }

    public static function manifest(Manifest $manifest): self
    {
        return new self('manifest', $manifest->id, $manifest->number);
    }

    public static function transit(): self
    {
        return new self('transit', null, 'On the way');
    }

    public static function carrier(CarrierAccount $account): self
    {
        return new self('carrier', $account->id, $account->name);
    }

    public static function lost(): self
    {
        return new self('lost', null, 'Lost');
    }

    /** From the columns of a custody entry. */
    public static function of(string $type, ?int $id, string $name): self
    {
        return new self($type, $id, $name);
    }
}
