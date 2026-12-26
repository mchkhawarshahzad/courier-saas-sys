<?php

namespace App\Modules\Returns;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Dispatch\DeliveryRecorder;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\Identity\Models\User;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\ReturnRecords;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Parcels on their way back: to the sender, collected from the receiver, or exchanged at the door. */
class Returns
{
    public function __construct(
        private readonly ReturnRecords $records,
        private readonly Splitter $splitter,
        private readonly StatusMachine $machine,
        private readonly ShipmentBooker $booker,
        private readonly DeliveryRecorder $recorder,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> kinds that make sense for this shipment now */
    public function possible(Shipment $shipment): array
    {
        if (ShipmentReturn::query()->where('open_shipment', $shipment->id)->exists()) {
            return [];
        }

        return match (true) {
            $shipment->category === StatusCategory::Delivered && $shipment->relation !== 'reverse' => ['reverse', 'exchange'],
            $shipment->isClosed(), in_array($shipment->category, [StatusCategory::Booked, StatusCategory::Pickup, StatusCategory::Returning], true) => [],
            $shipment->piece_count > 1 => ['origin', 'part'],
            default => ['origin'],
        };
    }

    /**
     * Asks for a return. Someone with the right to decide authorises it at once.
     *
     * @param  array{kind: string, reason: string, note?: ?string, charge?: ?string, pieces?: list<string>, new_pieces?: list<array<string, mixed>>, operation_id?: string}  $data
     */
    public function ask(User $actor, Shipment $shipment, array $data): ShipmentReturn
    {
        return DB::transaction(function () use ($actor, $shipment, $data) {
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if (! in_array($data['kind'], $this->possible($locked), true)) {
                throw new DomainRuleViolation(__('This shipment already has an open return, or cannot be returned at this moment.'));
            }

            $pieces = $locked->pieces()->get();
            $chosen = $data['kind'] === 'origin' ? $pieces : $pieces->whereIn('barcode', $data['pieces'] ?? [])->values();

            if ($chosen->isEmpty()) {
                throw new DomainRuleViolation(__('Choose the pieces that come back.'));
            }

            if ($data['kind'] === 'part') {
                if ($chosen->count() === $pieces->count()) {
                    throw new DomainRuleViolation(__('These are all pieces. Return the whole shipment instead.'));
                }

                Engagements::assertFree($locked);
                $locked = $this->splitter->split($locked, $chosen->toBase(), $actor);
            }

            $return = ShipmentReturn::create([
                'number' => $this->records->number(), 'shipment_id' => $locked->id, 'kind' => $data['kind'], 'reason' => $data['reason'], 'note' => $data['note'] ?? null, 'requested_by' => $actor->id, 'currency' => $locked->currency,
            ]);
            $return->pieces()->attach($chosen->mapWithKeys(fn (ShipmentPiece $p) => [$p->id => ['tenant_id' => $p->tenant_id]])->all());
            $this->audit->record('return.requested', "Asked for the return {$return->number}", $return, [], ['shipment' => $locked->tracking_no, 'kind' => $data['kind']]);

            if ($actor->hasPermission('returns.authorise')) {
                $this->authorise($actor, $return, $data['charge'] ?? null);
            }

            OperationsChanged::announce('returns');

            return $return;
        }, attempts: 3);
    }

    public function authorise(User $actor, ShipmentReturn $return, ?string $charge = null): void
    {
        DB::transaction(function () use ($actor, $return, $charge) {
            $locked = $this->waiting($actor, $return);
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($locked->shipment_id);
            $locked->update(['status' => 'authorised', 'decided_by' => $actor->id, 'decided_at' => now(), 'charge' => Money::of($charge ?: '0', $shipment->currency)->amount()]);
            $this->audit->record('return.authorised', "Authorised the return {$locked->number}", $locked, [], ['charge' => $locked->charge]);

            if (in_array($locked->kind, ['origin', 'part'], true)) {
                Engagements::assertFree($shipment);
                $this->machine->reach($shipment, ['return_initiated'], $actor, [
                    'operation_id' => $this->operation($locked, 'start'), 'remarks' => mb_substr(__(ShipmentReturn::REASONS[$locked->reason]).($locked->note ? ": {$locked->note}" : ''), 0, 500),
                ], ['received_origin', 'received_hub', 'received_destination', 'sorting', 'on_hold', 'delivery_failed']);
            } else {
                $this->bookBack($actor, $locked, $shipment);
            }

            $return->setRawAttributes($locked->refresh()->getAttributes(), true)->unsetRelations();
            OperationsChanged::announce('returns');
        }, attempts: 3);
    }

    public function decline(User $actor, ShipmentReturn $return, string $note): void
    {
        DB::transaction(function () use ($actor, $return, $note) {
            $locked = $this->waiting($actor, $return);
            $locked->update(['status' => 'declined', 'decided_by' => $actor->id, 'decided_at' => now(), 'note' => mb_substr(trim(($locked->note ? "{$locked->note}. " : '').$note), 0, 500)]);
            $this->audit->record('return.declined', "Declined the return {$locked->number}", $locked, [], ['note' => $note]);
            OperationsChanged::announce('returns');
        });
    }

    /**
     * The sender takes the parcel at the counter.
     *
     * @param  array<string, mixed>  $data  see DeliveryRecorder
     */
    public function handOver(User $actor, ShipmentReturn $return, array $data): void
    {
        DB::transaction(function () use ($actor, $return, $data) {
            $shipment = $return->shipment;

            if ($shipment->category !== StatusCategory::Returning || $shipment->current_branch_id !== $shipment->origin_branch_id) {
                throw new DomainRuleViolation(__('This parcel is not yet at :branch, where the sender collects it.', ['branch' => $shipment->origin->title()]));
            }

            $proof = $this->recorder->deliver($shipment, $actor, $data);
            $return->refresh()->update(['handed_to' => $data['recipient'], 'signature_file_id' => $proof->signature_file_id]);
            OperationsChanged::announce('returns');
        }, attempts: 3);
    }

    /** The merchant says whether the parcel came back in order. */
    public function answer(User $user, ShipmentReturn $return, bool $good, ?string $note): void
    {
        DB::transaction(function () use ($user, $return, $good, $note) {
            $locked = ShipmentReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->status !== 'completed' || $locked->merchant_answer !== null) {
                throw new DomainRuleViolation(__('This return is not waiting for your confirmation.'));
            }

            if (! $good && blank($note)) {
                throw new DomainRuleViolation(__('Describe the problem.'));
            }

            $locked->update(['merchant_answer' => $good ? 'confirmed' : 'problem', 'merchant_note' => $note, 'merchant_user_id' => $user->id, 'merchant_answered_at' => now()]);
            $this->audit->record('return.answered', $good ? "Confirmed the return {$locked->number}" : "Reported a problem with the return {$locked->number}", $locked, [], ['note' => $note]);
            OperationsChanged::announce('returns');
        });
    }

    /** A reverse pickup or exchange ends when its shipments have arrived. Called when a shipment closes. */
    public static function settleLinked(Shipment $shipment, ?string $recipient): void
    {
        $return = ShipmentReturn::query()->with('reverse', 'exchange')->where('status', 'authorised')
            ->where(fn ($q) => $q->where('reverse_shipment_id', $shipment->id)->orWhere('exchange_shipment_id', $shipment->id))->lockForUpdate()->first();
        $linked = collect([$return?->reverse, $return?->exchange])->filter()->map->refresh();

        if ($return === null || $linked->contains(fn (Shipment $s) => ! $s->isClosed())) {
            return;
        }

        $back = $return->reverse;
        $return->update($back->category === StatusCategory::Delivered
            ? ['status' => 'completed', 'completed_at' => now(), 'handed_to' => $back->is($shipment) ? $recipient : $back->proofs()->latest('id')->value('recipient')]
            : ['status' => 'cancelled', 'completed_at' => now()]);

        if ($return->status === 'completed') {
            app(ShipmentMoney::class)->returnCompleted($return);
        }
    }

    /** Books the way back, and for an exchange the new parcel too. */
    private function bookBack(User $actor, ShipmentReturn $return, Shipment $shipment): void
    {
        $pieces = $return->pieces()->get();
        $size = fn (ShipmentPiece $p) => ['weight' => $p->weight, 'length' => $p->length, 'width' => $p->width, 'height' => $p->height, 'contents' => $p->contents];
        $party = fn (string $side) => collect(['name', 'company', 'phone', 'email', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'])->mapWithKeys(fn ($k) => [$k => $shipment->getAttribute("{$side}_{$k}")])->all();
        // The merchant pays: on account, or in cash when the parcel comes back.
        $account = in_array($shipment->merchant?->billing_type, ['account', 'prepaid'], true);
        $common = [
            'service' => $shipment->service->ulid, 'merchant' => $shipment->merchant?->ulid, 'order_ref' => $shipment->order_ref, 'parent_id' => $shipment->id,
            'category' => $shipment->parcelCategory?->ulid, 'insured' => false, 'instructions' => $return->number,
        ];
        $here = $shipment->destination ?? $shipment->origin;
        $reverse = $this->booker->book([
            ...$common, 'relation' => 'reverse', 'sender' => $party('receiver'), 'receiver' => $party('sender'), 'pieces' => $pieces->map($size)->all(),
            'origin_branch' => $here->ulid, 'destination_branch' => $shipment->origin->ulid, 'payment_method' => $account ? 'account' : 'receiver_pays', 'pickup_date' => null,
        ], $actor, 'return', $this->operation($return, 'reverse'));
        $new = null;

        if ($return->kind === 'exchange') {
            $new = $this->booker->book([
                ...$common, 'relation' => 'exchange', 'sender' => $party('sender'), 'receiver' => $party('receiver'), 'pieces' => $pieces->map($size)->all(),
                'origin_branch' => $shipment->origin->ulid, 'destination_branch' => $here->ulid, 'payment_method' => $account ? 'account' : 'sender_cash',
            ], $actor, 'return', $this->operation($return, 'exchange'));
        }

        $return->update(['reverse_shipment_id' => $reverse->id, 'exchange_shipment_id' => $new?->id]);
    }

    private function waiting(User $actor, ShipmentReturn $return): ShipmentReturn
    {
        if (! $actor->hasPermission('returns.authorise')) {
            throw new DomainRuleViolation(__('Your role does not allow deciding about returns.'));
        }

        $locked = ShipmentReturn::query()->lockForUpdate()->findOrFail($return->id);

        return $locked->status === 'requested' ? $locked : throw new DomainRuleViolation(__('This return has been decided already.'));
    }

    private function operation(ShipmentReturn $return, string $step): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "return:{$return->ulid}:{$step}")->toString();
    }
}
