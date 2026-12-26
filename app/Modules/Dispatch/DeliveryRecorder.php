<?php

namespace App\Modules\Dispatch;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Core\Support\Moment;
use App\Modules\Carriers\CarrierProgress;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Identity\Models\User;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Returns\Splitter;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\ReturnRecords;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** The only way a shipment becomes "delivered", for riders and staff alike, so the company's proof rules always hold. */
class DeliveryRecorder
{
    public function __construct(
        private readonly StatusMachine $machine,
        private readonly DeliveryCodes $codes,
        private readonly TenantStorage $storage,
        private readonly Splitter $splitter,
        private readonly ReturnRecords $returns,
        private readonly ShipmentMoney $money,
    ) {}

    /**
     * @param  array{operation_id: string, recipient: ?string, relation?: ?string, signature?: UploadedFile|StoredFile|null, photo?: UploadedFile|StoredFile|null, code?: ?string, position?: ?array{0: string, 1: string}, note?: ?string, collected?: ?string, pieces?: ?list<string>, to?: string, expected?: ?string}  $data  "pieces" lists the barcodes handed over when not all were
     */
    public function deliver(Shipment $shipment, User $user, array $data, ?RunStop $stop = null): ProofOfDelivery
    {
        if ($done = $this->repeated($shipment, $data['operation_id'])) {
            return $done;
        }

        $this->assertProof($data);

        if (($data['code'] ?? null) !== null) {
            // On its own, so a wrong try counts even though nothing else is saved.
            $this->codes->verify($shipment, $data['code']);
        }

        return DB::transaction(function () use ($shipment, $user, $data, $stop) {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($done = $this->repeated($locked, $data['operation_id'])) {
                return $done;
            }

            $back = $stop?->kind === 'return' || $locked->category === StatusCategory::Returning;
            $to = $data['to'] ?? ($back ? 'returned' : 'delivered');
            $total = $locked->piece_count;

            if ($stop === null) {
                $this->assertStaffMay($locked, $user, $to, $data['expected'] ?? null);
            }

            $holder = $locked->location;
            $owed = $this->money->due($locked, $back);
            $due = $owed['total'];
            $rest = $this->notTaken($locked, $data['pieces'] ?? null);
            $collected = Money::of(($data['collected'] ?? null) ?: '0', $locked->currency);
            $this->assertMoney($due, $collected, $rest->isNotEmpty());
            $attempt = DeliveryAttempt::create([
                'shipment_id' => $locked->id, 'run_stop_id' => $stop?->id, 'rider_id' => $stop?->run->rider_id, 'user_id' => $user->id, 'kind' => $back ? 'return' : 'delivery',
                'outcome' => $rest->isEmpty() ? 'done' : 'part', 'note' => $data['note'] ?? null, 'latitude' => $data['position'][0] ?? null, 'longitude' => $data['position'][1] ?? null,
                'operation_id' => $data['operation_id'], 'occurred_at' => Moment::now(),
            ]);

            if ($rest->isNotEmpty()) {
                $this->sendBack($locked, $rest, $user, $stop, $data);
            }

            $this->machine->reach($locked, [$to], $user, [
                'operation_id' => Uuid::uuid5($data['operation_id'], 'status')->toString(), 'received_by' => $data['recipient'], 'remarks' => $data['note'] ?? null,
                'position' => $data['position'] ?? null, 'cause' => 'delivery',
            ], $back ? ['return_initiated', 'returning'] : []);
            $proof = ProofOfDelivery::create([
                'attempt_id' => $attempt->id, 'shipment_id' => $locked->id, 'recipient' => $data['recipient'], 'relation' => $data['relation'] ?? null,
                'signature_file_id' => isset($data['signature']) ? $this->keep($data['signature']) : null,
                'photo_file_id' => isset($data['photo']) ? $this->keep($data['photo']) : null,
                'code_verified_at' => ($data['code'] ?? null) !== null ? now() : null, 'latitude' => $data['position'][0] ?? null, 'longitude' => $data['position'][1] ?? null,
                'amount_due' => $due->amount(), 'amount_collected' => $collected->amount(), 'currency' => $locked->currency, 'pieces' => $total - $rest->count(), 'pieces_total' => $total,
                'note' => $data['note'] ?? null, 'delivered_by' => $stop ? $stop->run->rider->user->name : $user->name, 'delivered_at' => Moment::now(),
            ]);
            DB::table('delivery_codes')->where('shipment_id', $locked->id)->delete();
            $stop?->update(['status' => 'done', 'closed_at' => Moment::now()]);
            $this->money->handedOver($locked, $owed, $collected, $back, $user, $stop?->run->rider, $holder);
            $shipment->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
            OperationsChanged::announce('runs');

            return $proof;
        }, attempts: 3);
    }

    /**
     * Delivered by another carrier, which reports it. Its own proof stays with it, so ours says only who told us.
     *
     * @param  array{operation_id: string, actor: string, at: Carbon, place: ?string, holder?: Holder, quiet: bool}  $details
     */
    public function carried(Shipment $locked, CarrierShipment $handover, ?string $recipient, array $details): void
    {
        $owed = $this->money->due($locked, false);
        $attempt = DeliveryAttempt::create(['shipment_id' => $locked->id, 'user_id' => $handover->user_id, 'kind' => 'delivery', 'outcome' => 'done', 'note' => $handover->number, 'operation_id' => $details['operation_id'], 'occurred_at' => $details['at']]);
        // The receiver has it now, not the carrier.
        unset($details['holder']);
        $this->machine->reach($locked, ['delivered'], $handover->user, [...$details, 'received_by' => $recipient, 'cause' => 'delivery'], CarrierProgress::VIA);
        ProofOfDelivery::create([
            'attempt_id' => $attempt->id, 'shipment_id' => $locked->id, 'recipient' => $recipient ?? __('Reported by :name', ['name' => $handover->account->name]), 'amount_due' => $owed['total']->amount(), 'amount_collected' => $owed['total']->amount(),
            'currency' => $locked->currency, 'pieces' => $locked->piece_count, 'pieces_total' => $locked->piece_count, 'delivered_by' => $handover->account->name, 'delivered_at' => $locked->delivered_at,
        ]);
        DB::table('delivery_codes')->where('shipment_id', $locked->id)->delete();
        $this->money->handedOver($locked, $owed, $owed['total'], false, $handover->user, null, $handover->branch, $handover->partner);
        OperationsChanged::announce('runs');
    }

    /** The rider app has sent its files before the delivery itself. */
    private function keep(UploadedFile|StoredFile $file): int
    {
        return ($file instanceof StoredFile ? $file : $this->storage->store($file, 'proofs'))->id;
    }

    /** @param  array<string, mixed>  $data */
    private function assertProof(array $data): void
    {
        if (blank($data['recipient'] ?? null)) {
            throw new DomainRuleViolation(__('Enter the name of the person who received the parcel.'));
        }

        foreach (DeliverySettings::current()->required() as $proof) {
            if (blank($data[$proof] ?? null)) {
                throw new DomainRuleViolation(__([
                    'signature' => 'Ask the receiver to sign.', 'photo' => 'Take a photo of the delivery.', 'code' => 'Ask the receiver for the delivery code.',
                    'position' => 'Your position is missing. Allow the browser to use your location.',
                ][$proof]));
            }
        }
    }

    private function assertStaffMay(Shipment $shipment, User $user, string $to, ?string $expected): void
    {
        Engagements::assertFree($shipment);
        $status = $this->machine->statuses()->get($to);

        if ($expected !== null && $expected !== $shipment->status) {
            throw new DomainRuleViolation(__('Someone has already changed this shipment. Load the page again.'));
        }

        if ($status === null || ! $user->hasPermission($status->permission)) {
            throw new DomainRuleViolation(__('Your role does not allow the status ":status".', ['status' => $status->label ?? $to]));
        }
    }

    /**
     * @param  list<string>|null  $taken
     * @return Collection<int, ShipmentPiece>
     */
    private function notTaken(Shipment $shipment, ?array $taken): Collection
    {
        if ($taken === null) {
            return collect();
        }

        $pieces = $shipment->pieces()->get();

        if ($taken === [] || array_diff($taken, $pieces->pluck('barcode')->all()) !== []) {
            throw new DomainRuleViolation(__('Tick the pieces that were handed over. If none was, record why the delivery failed.'));
        }

        return $pieces->whereNotIn('barcode', $taken)->values()->toBase();
    }

    private function assertMoney(Money $due, Money $collected, bool $part): void
    {
        if ($part ? $due->minus($collected)->isNegative() : ! $collected->equals($due)) {
            throw new DomainRuleViolation($part
                ? __('More than :amount cannot be collected here.', ['amount' => $due->format()])
                : __('The amount to pay is :amount. Enter the amount you collected, or record that they could not pay.', ['amount' => $due->format()]));
        }
    }

    /**
     * Pieces the receiver did not take become a shipment of their own, which waits for the decision to return.
     *
     * @param  Collection<int, ShipmentPiece>  $rest
     * @param  array<string, mixed>  $data
     */
    private function sendBack(Shipment $shipment, Collection $rest, User $user, ?RunStop $stop, array $data): void
    {
        $child = $this->splitter->split($shipment, $rest, $user);

        if ($stop) {
            RunStop::create(['run_id' => $stop->run_id, 'kind' => $stop->kind, 'shipment_id' => $child->id, 'sequence' => $stop->sequence, 'status' => 'failed', 'loaded_at' => $stop->loaded_at, 'closed_at' => Moment::now()]);
        }

        if ($child->category !== StatusCategory::Returning) {
            $this->machine->reach($child, ['delivery_failed'], $user, [
                'operation_id' => Uuid::uuid5($data['operation_id'], 'rest')->toString(), 'remarks' => __('Not taken at the door'), 'position' => $data['position'] ?? null,
            ]);
            $return = ShipmentReturn::create([
                'number' => $this->returns->number(), 'shipment_id' => $child->id, 'kind' => 'part', 'reason' => 'refused', 'note' => $data['note'] ?? null, 'requested_by' => $user->id, 'currency' => $child->currency,
            ]);
            $return->pieces()->attach($rest->mapWithKeys(fn (ShipmentPiece $p) => [$p->id => ['tenant_id' => $p->tenant_id]])->all());
        }
    }

    private function repeated(Shipment $shipment, string $operationId): ?ProofOfDelivery
    {
        $attempt = DeliveryAttempt::query()->with('proof')->where('operation_id', $operationId)->first();

        return $attempt === null || $attempt->shipment_id === $shipment->id ? $attempt?->proof
            : throw new DomainRuleViolation(__('This request was already used for another shipment. Reload the page.'));
    }
}
