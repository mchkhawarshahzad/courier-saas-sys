<?php

namespace App\Modules\Merchants;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Merchants\Notifications\RequestAnswered;
use App\Modules\Messaging\Happenings;
use App\Modules\Returns\Returns;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Pickups, cancellations and returns: asked for by a merchant, decided by staff through the normal workflow. */
class MerchantRequests
{
    /** The status an accepted request leads to. */
    private const STEP = ['pickup' => 'pickup_requested', 'cancellation' => 'cancelled', 'return' => 'return_initiated'];

    public function __construct(private readonly StatusMachine $machine, private readonly AuditLogger $audit, private readonly Returns $returns, private readonly Happenings $happenings) {}

    /** Whether asking makes sense for this shipment at this moment. */
    public function possible(string $kind, Shipment $shipment): bool
    {
        return match ($kind) {
            'pickup' => $shipment->category === StatusCategory::Booked,
            // Once received, the way back is a return.
            'cancellation' => in_array($shipment->category, [StatusCategory::Booked, StatusCategory::Pickup], true) && $this->machine->next($shipment)->has('cancelled'),
            default => $this->returns->possible($shipment) !== [] && ! in_array($shipment->category, [StatusCategory::Booked, StatusCategory::Pickup], true),
        };
    }

    /**
     * @param  list<string>  $shipments  ulids
     * @param  array{address?: ?string, wanted_date?: ?string, wanted_window?: ?string, parcels?: ?int, reason?: ?string}  $details
     */
    public function ask(User $user, string $kind, array $shipments, array $details): ShipmentRequest
    {
        return DB::transaction(function () use ($user, $kind, $shipments, $details) {
            $found = Shipment::query()->visibleTo($user)->whereIn('ulid', $shipments)->orderBy('id')->lockForUpdate()->get();

            if ($found->count() !== count(array_unique($shipments)) || ($kind !== 'pickup' && $found->isEmpty())) {
                throw new DomainRuleViolation(__('Choose shipments from your list.'));
            }

            $waiting = ShipmentRequest::query()->whereIn('status', $kind === 'pickup' ? ['open', 'accepted'] : ['open'])->where('kind', $kind)
                ->whereHas('shipments', fn ($q) => $q->whereIn('shipments.id', $found->modelKeys()))->exists();

            if ($waiting) {
                throw new DomainRuleViolation(__('There is already a request for this shipment.'));
            }

            foreach ($found as $shipment) {
                if (! $this->possible($kind, $shipment)) {
                    throw new DomainRuleViolation(__(':number is too far along for this request.', ['number' => $shipment->tracking_no]));
                }
            }

            $address = ($details['address'] ?? null) ? Address::query()->ownedBy($user)->places()->where('ulid', $details['address'])->first() : null;

            if ($kind === 'pickup' && $address === null) {
                throw new DomainRuleViolation(__('Choose the address where we collect.'));
            }

            $request = ShipmentRequest::create([
                'merchant_id' => $user->merchant_id, 'user_id' => $user->id, 'kind' => $kind, 'address_id' => $address?->id,
                ...collect($details)->only(['wanted_date', 'wanted_window', 'parcels', 'reason'])->all(),
            ]);
            $request->shipments()->attach($found->mapWithKeys(fn (Shipment $s) => [$s->id => ['tenant_id' => $s->tenant_id]])->all());
            $this->audit->record("request.{$kind}", "Asked for a {$kind}", $request, [], ['shipments' => $found->pluck('tracking_no')->all()]);

            return $request;
        }, attempts: 3);
    }

    public function withdraw(ShipmentRequest $request): void
    {
        DB::transaction(function () use ($request) {
            $locked = $this->open($request);
            $locked->update(['status' => 'withdrawn']);
            $this->audit->record('request.withdrawn', 'Withdrew a request', $locked);
        });
    }

    public function accept(User $actor, ShipmentRequest $request, ?string $reply): void
    {
        DB::transaction(function () use ($actor, $request, $reply) {
            $locked = $this->open($request);
            $this->authorize($actor, $locked);
            $step = self::STEP[$locked->kind];

            foreach ($this->shipments($locked) as $shipment) {
                // Already collected or brought in: a pickup has nothing left to do for it.
                if ($locked->kind === 'pickup' && ! $this->machine->next($shipment)->has($step)) {
                    continue;
                }

                if ($locked->kind === 'return') {
                    $this->returns->ask($actor, $shipment, [
                        'kind' => $shipment->isClosed() ? 'reverse' : 'origin', 'reason' => 'merchant', 'note' => $locked->reason, 'pieces' => $shipment->pieces()->pluck('barcode')->all(),
                    ]);

                    continue;
                }

                $this->machine->move($shipment, $step, $actor, [
                    'operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "request:{$locked->ulid}:{$shipment->ulid}")->toString(),
                    'remarks' => mb_substr(__('Asked for by the merchant').($locked->reason ? ": {$locked->reason}" : ''), 0, 500),
                ]);
            }

            $this->close($actor, $locked, $locked->kind === 'pickup' ? 'accepted' : 'done', $reply);
        }, attempts: 3);
    }

    public function decline(User $actor, ShipmentRequest $request, string $reply): void
    {
        DB::transaction(function () use ($actor, $request, $reply) {
            $locked = $this->open($request);
            $this->authorize($actor, $locked);
            $this->close($actor, $locked, 'declined', $reply);
        });
    }

    /** A pickup that was promised has happened. */
    public function complete(User $actor, ShipmentRequest $request): void
    {
        DB::transaction(function () use ($actor, $request) {
            $locked = ShipmentRequest::query()->lockForUpdate()->findOrFail($request->id);
            $this->authorize($actor, $locked);

            if ($locked->status !== 'accepted') {
                throw new DomainRuleViolation(__('This request is not waiting for a pickup.'));
            }

            $locked->update(['status' => 'done']);
            $this->audit->record('request.done', 'Closed a pickup request', $locked);
        });
    }

    /** @return Collection<int, Shipment> */
    private function shipments(ShipmentRequest $request): Collection
    {
        return Shipment::query()->with('origin', 'location')->whereIn('id', DB::table('shipment_request_items')->where('shipment_request_id', $request->id)->select('shipment_id'))->orderBy('id')->get()->toBase();
    }

    private function open(ShipmentRequest $request): ShipmentRequest
    {
        $locked = ShipmentRequest::query()->lockForUpdate()->findOrFail($request->id);

        return $locked->status === 'open' ? $locked : throw new DomainRuleViolation(__('This request has been answered already.'));
    }

    private function authorize(User $actor, ShipmentRequest $request): void
    {
        if (! $actor->hasPermission(ShipmentRequest::KINDS[$request->kind][1])) {
            throw new DomainRuleViolation(__('Your role does not allow deciding this kind of request.'));
        }
    }

    private function close(User $actor, ShipmentRequest $request, string $status, ?string $reply): void
    {
        $request->update(['status' => $status, 'reply' => $reply, 'decided_by' => $actor->id, 'decided_at' => now()]);
        $this->audit->record("request.{$status}", ($status === 'declined' ? 'Declined' : 'Accepted')." a {$request->kind} request", $request, [], ['reply' => $reply]);
        $this->happenings->add('request.answered', $request->merchant_id, $request->id);
        $asker = $request->user()->first();

        if ($asker?->is_active) {
            $asker->notify(new RequestAnswered($request->kind, $status !== 'declined', $reply));
        }
    }
}
