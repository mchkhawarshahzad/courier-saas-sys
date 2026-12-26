<?php

namespace App\Modules\Shipments;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentAttachment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Changes after booking that are not a status: contacts, delivery details and files. Weights and prices stay as booked. */
class ShipmentEditor
{
    public const MAX_FILES = 20;

    public function __construct(private readonly AuditLogger $audit, private readonly TenantStorage $storage) {}

    /** @param  array<string, mixed>  $data */
    public function update(Shipment $shipment, array $data): void
    {
        DB::transaction(function () use ($shipment, $data) {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            $this->assertOpen($locked);
            $locked->fill($data)->save();
            $this->audit->recordChanges('shipment.updated', "Edited the shipment {$locked->tracking_no}", $locked);
        });
    }

    public function attach(Shipment $shipment, User $user, UploadedFile $file, ?ShipmentEvent $event = null): ShipmentAttachment
    {
        return DB::transaction(function () use ($shipment, $user, $file, $event) {
            Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($shipment->attachments()->count() >= self::MAX_FILES) {
                throw new DomainRuleViolation(__('A shipment can have up to :count files.', ['count' => self::MAX_FILES]));
            }

            $stored = $this->storage->store($file, 'shipments');

            return ShipmentAttachment::create(['shipment_id' => $shipment->id, 'event_id' => $event?->id, 'stored_file_id' => $stored->id, 'user_id' => $user->id]);
        });
    }

    public function detach(ShipmentAttachment $attachment, Shipment $shipment): void
    {
        if ($attachment->event_id !== null) {
            throw new DomainRuleViolation(__('This file is part of the shipment history and cannot be removed.'));
        }

        DB::transaction(function () use ($attachment, $shipment) {
            $file = $attachment->file;
            $attachment->delete();
            $this->storage->delete($file);
            $this->audit->record('shipment.file_removed', "Removed the file {$file->original_name} from {$shipment->tracking_no}", $shipment);
        });
    }

    private function assertOpen(Shipment $shipment): void
    {
        if ($shipment->isClosed()) {
            throw new DomainRuleViolation(__('This shipment is closed and can no longer be edited.'));
        }
    }
}
