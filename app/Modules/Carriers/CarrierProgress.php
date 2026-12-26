<?php

namespace App\Modules\Carriers;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Moment;
use App\Modules\Carriers\Models\CarrierEvent;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Dispatch\DeliveryRecorder;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Custody;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Holder;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Turns what a carrier reports into our own statuses, by the workflow of the company. Each report counts once. */
class CarrierProgress
{
    /** Steps our workflow may need in between. Customers do not see them, because the carrier did not report them. */
    public const VIA = ['sorting', 'in_transit', 'received_hub', 'received_destination', 'out_for_delivery', 'delivery_failed', 'return_initiated', 'returning'];

    /** group of the carrier => our status, and what a person can choose from when typing it in */
    public const GROUPS = [
        'transit' => ['in_transit', 'On the way'], 'facility' => ['in_transit', 'Arrived at a branch of theirs'], 'out_for_delivery' => ['out_for_delivery', 'Out for delivery'], 'failed' => ['delivery_failed', 'Could not be delivered'],
        'held' => ['on_hold', 'On hold'], 'returning' => ['returning', 'On the way back to us'], 'delivered' => ['delivered', 'Delivered'], 'returned' => ['returning', 'Back at our branch'],
    ];

    public function __construct(private readonly StatusMachine $machine, private readonly DeliveryRecorder $deliveries, private readonly Custody $custody) {}

    /**
     * @param  list<array{at: string, words: string, group: string|null, place?: string|null, recipient?: string|null}>  $events
     * @param  User|null  $typed  who typed them in, when the carrier did not send them
     */
    public function report(CarrierShipment $handover, array $events, ?User $typed = null): CarrierShipment
    {
        usort($events, fn ($a, $b) => Carbon::parse($a['at']) <=> Carbon::parse($b['at']));

        foreach ($events as $e) {
            $at = Carbon::parse($e['at'])->utc();
            $print = hash('sha256', implode('|', [$at->getTimestamp(), $e['group'], $e['words'], $e['place'] ?? '']));

            // Some carriers send local times without a zone. Nothing has happened later than now.
            $at = $at->min(now());

            $handover = DB::transaction(function () use ($handover, $e, $at, $print, $typed) {
                // The shipment first, as everywhere, so that two changes never wait for each other.
                $shipment = Shipment::query()->lockForUpdate()->findOrFail($handover->shipment_id);
                $h = CarrierShipment::query()->with('account')->lockForUpdate()->findOrFail($handover->id);

                if ($h->state !== 'booked' || CarrierEvent::query()->where('handover_id', $h->id)->where('fingerprint', $print)->exists()) {
                    return $h;
                }

                $event = CarrierEvent::create([
                    'handover_id' => $h->id, 'words' => mb_substr($e['words'], 0, 191), 'group' => $e['group'], 'place' => $e['place'] ?? null, 'happened_at' => $at, 'user_id' => $typed?->id, 'fingerprint' => $print,
                ]);

                try {
                    DB::transaction(fn () => $this->follow($h, $shipment, $event, $e['recipient'] ?? null));
                    $h->update(['problem' => null]);
                } catch (DomainRuleViolation $refusal) {
                    if ($typed !== null) {
                        throw $refusal;
                    }

                    $h->refresh()->update(['problem' => mb_substr("{$event->words}: {$refusal->getMessage()}", 0, 500)]);
                }

                return $h;
            }, attempts: 3);
        }

        return $handover;
    }

    private function follow(CarrierShipment $h, Shipment $shipment, CarrierEvent $event, ?string $recipient): void
    {
        $group = $event->group;
        $holder = Holder::carrier($h->account);
        $details = [
            'operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "carrier:{$h->ulid}:{$event->id}")->toString(), 'actor' => $h->account->name, 'place' => $event->place, 'at' => $event->happened_at, 'holder' => $holder, 'quiet' => true,
            'remarks' => in_array($group, ['failed', 'held', 'returning', 'returned'], true) ? $event->words : null,
        ];

        if ($group !== null && isset(self::GROUPS[$group])) {
            $h->left_at ??= $event->happened_at;
        }

        if ($group === 'cancelled') {
            $h->update(['state' => 'cancelled', 'ended_at' => now()]);

            return;
        }

        if ($group === 'lost' || $group === 'damaged') {
            // Closing a shipment as lost opens claims, so a person decides.
            throw new DomainRuleViolation(__('Ask the carrier, then take the parcel back here and record it.'));
        }

        if ($group === 'delivered') {
            $this->deliveries->carried($shipment, $h, $recipient, $details);
            $h->update(['state' => 'done', 'ended_at' => now()]);

            return;
        }

        if (! isset(self::GROUPS[$group ?? ''])) {
            return;
        }

        $target = self::GROUPS[$group][0];
        $backwards = in_array($group, ['transit', 'facility'], true) && ! in_array($shipment->category, [C::Booked, C::Facility, C::Transit, C::Held], true);

        if (! $backwards && $shipment->status !== $target) {
            $this->machine->reach($shipment, [$target], $h->user, $details, self::VIA);
        }

        if ($group === 'returned') {
            // Back with us. It goes home from here like any other return.
            $this->custody->give($shipment, Holder::branch($h->branch), 'carrier', $h->user);
            $shipment->update(['current_branch_id' => $h->branch_id]);
            $h->update(['state' => 'done', 'ended_at' => now()]);
        }

        $h->isDirty() && $h->save();
    }

    /** Asks the carrier. A carrier that does not answer now is asked again later. */
    public function sync(CarrierShipment $handover): CarrierShipment
    {
        $handover->update(['asked_at' => Moment::now()]);

        try {
            $seen = $handover->account->adapter()->track($handover->account, (string) $handover->number);
        } catch (CarrierError $e) {
            $handover->update(['problem' => mb_substr($e->getMessage(), 0, 500)]);

            return $handover;
        }

        $handover->problem === null || $handover->update(['problem' => null]);

        return $this->report($handover, $seen['events']);
    }
}
