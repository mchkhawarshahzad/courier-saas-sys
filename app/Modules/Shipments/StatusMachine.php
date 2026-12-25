<?php

namespace App\Modules\Shipments;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Shipments\Models\ShipmentStatusRule;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The only code that changes a shipment's status. The shipment row is locked while the rules are checked. */
class StatusMachine
{
    /** @var array<int, Collection<string, ShipmentStatus>> by company */
    private array $statuses = [];

    /** @var array<int, Collection<string, Collection<int, ShipmentStatusRule>>> by company */
    private array $rules = [];

    public function __construct(private readonly BranchAccess $access, private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @return Collection<string, ShipmentStatus> by code, in the company's order */
    public function statuses(): Collection
    {
        return $this->statuses[$this->context->idOrFail()] ??= ShipmentStatus::query()->orderBy('sort_order')->orderBy('id')->get()->toBase()->keyBy('code');
    }

    /** @return Collection<string, ShipmentStatus> steps the workflow allows from here, whoever asks */
    public function next(Shipment $shipment): Collection
    {
        $rules = $this->rules[$this->context->idOrFail()] ??= ShipmentStatusRule::query()->get()->groupBy('from_status')->toBase();

        if ($shipment->isClosed()) {
            return collect();
        }

        $codes = $rules->get($shipment->status, collect())
            ->filter(fn (ShipmentStatusRule $r) => ! $r->same_branch_only || $shipment->destination_branch_id === $shipment->origin_branch_id)
            ->pluck('to_status')->all();

        if ($shipment->category === StatusCategory::Held && $shipment->held_from_status !== null) {
            $codes[] = $shipment->held_from_status;
        }

        return $this->statuses()->only($codes);
    }

    /** @return Collection<string, ShipmentStatus> steps this person may take */
    public function choices(Shipment $shipment, User $user): Collection
    {
        return $this->next($shipment)->filter(fn (ShipmentStatus $s) => $user->hasPermission($s->permission));
    }

    /**
     * @param  array{operation_id: string, expected?: ?string, branch?: ?Branch, remarks?: ?string, received_by?: ?string}  $details
     */
    public function move(Shipment $shipment, string $to, User $user, array $details): ShipmentEvent
    {
        return DB::transaction(function () use ($shipment, $to, $user, $details) {
            $locked = $this->lock($shipment);

            if ($done = $this->repeated($locked, $details['operation_id'])) {
                return $done;
            }

            $status = $this->statuses()->get($to);

            if (($details['expected'] ?? null) !== null && $details['expected'] !== $locked->status) {
                throw new DomainRuleViolation(__('Someone has already changed this shipment to ":status".', ['status' => $this->label($locked->status)]));
            }

            if (! $status || ! $this->next($locked)->has($to)) {
                throw new DomainRuleViolation(__(':number cannot go from ":from" to ":to".', ['number' => $locked->tracking_no, 'from' => $this->label($locked->status), 'to' => $this->label($to)]));
            }

            if (! $user->hasPermission($status->permission)) {
                throw new DomainRuleViolation(__('Your role does not allow the status ":status".', ['status' => $status->label]));
            }

            $branch = $this->branchOf($locked, $status, $user, $details['branch'] ?? null);

            if ($status->needs_remarks && blank($details['remarks'] ?? null)) {
                throw new DomainRuleViolation(__('":status" needs a remark that explains it.', ['status' => $status->label]));
            }

            if ($status->category === StatusCategory::Delivered && blank($details['received_by'] ?? null)) {
                throw new DomainRuleViolation(__('Enter the name of the person who received the parcel.'));
            }

            return $this->record($shipment, $locked, $status, 'status', $user, $branch, $details);
        }, attempts: 3);
    }

    /**
     * Part of booking at the counter, so it needs no permission of its own. When the
     * company has removed this step from its workflow the shipment stays "booked".
     */
    public function receiveAtCounter(Shipment $shipment, User $user, string $operationId): void
    {
        DB::transaction(function () use ($shipment, $user, $operationId) {
            $locked = $this->lock($shipment);

            if (! $this->repeated($locked, $operationId) && $this->next($locked)->has('received_origin')) {
                $this->record($shipment, $locked, $this->statuses()['received_origin'], 'status', $user, $locked->origin, ['operation_id' => $operationId]);
            }
        });
    }

    /** Reopens a closed shipment to the status it had before. Needs its own permission and a reason, and is audited. */
    public function correct(Shipment $shipment, User $user, string $reason, string $operationId): ShipmentEvent
    {
        return DB::transaction(function () use ($shipment, $user, $reason, $operationId) {
            $locked = $this->lock($shipment);

            if ($done = $this->repeated($locked, $operationId)) {
                return $done;
            }

            if (! $locked->isClosed()) {
                throw new DomainRuleViolation(__('This shipment is not closed, so there is nothing to correct.'));
            }

            if (! $user->hasPermission('shipments.correct') || ! $this->visible($locked, $user)) {
                throw new DomainRuleViolation(__('You may not correct this shipment.'));
            }

            $last = ShipmentEvent::query()->where('shipment_id', $locked->id)->where('to_status', $locked->status)->latest('id')->firstOrFail();
            $before = $this->statuses()->get((string) $last->from_status) ?? throw new DomainRuleViolation(__('The status before this one no longer exists.'));
            // The parcel is where it was last recorded as received.
            $branch = $before->category->departs() ? null : Branch::query()->find(
                ShipmentEvent::query()->where('shipment_id', $locked->id)->where('category', StatusCategory::Facility)->latest('id')->value('branch_id')
            );
            $from = $locked->status;
            $event = $this->record($shipment, $locked, $before, 'correction', $user, $branch, ['operation_id' => $operationId, 'remarks' => $reason], $branch?->id);
            $this->audit->record('shipment.corrected', "Reopened the shipment {$locked->tracking_no}", $locked, ['status' => $from], ['status' => $before->code, 'reason' => $reason]);

            return $event;
        });
    }

    private function lock(Shipment $shipment): Shipment
    {
        return Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
    }

    private function repeated(Shipment $shipment, string $operationId): ?ShipmentEvent
    {
        $event = ShipmentEvent::query()->where('operation_id', $operationId)->first();

        return $event === null || $event->shipment_id === $shipment->id ? $event
            : throw new DomainRuleViolation(__('This request was already used for another shipment. Reload the page.'));
    }

    private function branchOf(Shipment $shipment, ShipmentStatus $status, User $user, ?Branch $given): ?Branch
    {
        $arrives = $status->category->arrives();
        // Someone holding a parcel may receive it at their own branch, even when it was not routed there.
        $mayAct = $this->visible($shipment, $user) || ($arrives && $given && $this->access->sees($user, $given->id));

        if (! $mayAct || ($given && ! $this->access->sees($user, $given->id))) {
            throw new DomainRuleViolation(__('This shipment is not at a branch you work with.'));
        }

        $branch = $given ?? $shipment->location ?? ($arrives ? null : $shipment->origin);

        if (! $arrives) {
            return $branch;
        }

        if (! $branch || ! $branch->is_active) {
            throw new DomainRuleViolation(__('Choose the branch where the parcel is.'));
        }

        if ($status->code === 'received_origin' && $branch->id !== $shipment->origin_branch_id) {
            throw new DomainRuleViolation(__('The origin of this shipment is :branch, not the branch you chose.', ['branch' => $shipment->origin->title()]));
        }

        if ($status->code === 'received_destination' && $shipment->destination && $branch->id !== $shipment->destination_branch_id) {
            throw new DomainRuleViolation(__('This shipment is for :branch. Receive it as a hub, or change its destination first.', ['branch' => $shipment->destination->title()]));
        }

        return $branch;
    }

    /** @param  array{operation_id: string, remarks?: ?string, received_by?: ?string}  $details */
    private function record(Shipment $original, Shipment $shipment, ShipmentStatus $status, string $kind, User $user, ?Branch $branch, array $details, ?int $location = null): ShipmentEvent
    {
        $now = now();
        $category = $status->category;
        $event = ShipmentEvent::create([
            'shipment_id' => $shipment->id, 'kind' => $kind, 'from_status' => $shipment->status, 'to_status' => $status->code, 'category' => $category,
            'branch_id' => $branch?->id, 'user_id' => $user->id, 'actor_name' => $user->name, 'remarks' => $details['remarks'] ?? null,
            'received_by' => $details['received_by'] ?? null, 'is_public' => $status->is_public, 'operation_id' => $details['operation_id'], 'occurred_at' => $now,
        ]);

        $shipment->update([
            'held_from_status' => match (true) {
                $category !== StatusCategory::Held => null,
                $kind === 'correction' => ShipmentEvent::query()->where('shipment_id', $shipment->id)->where('kind', 'status')->where('to_status', $status->code)->latest('id')->value('from_status'),
                $shipment->category === StatusCategory::Held => $shipment->held_from_status,
                default => $shipment->status,
            },
            'status' => $status->code, 'category' => $category, 'status_changed_at' => $now,
            'current_branch_id' => match (true) {
                $kind === 'correction' => $location,
                $category->arrives() => $branch?->id,
                $category->departs() => null,
                default => $shipment->current_branch_id,
            },
            'destination_branch_id' => $shipment->destination_branch_id ?? ($status->code === 'received_destination' ? $branch?->id : null),
            'delivered_at' => $category === StatusCategory::Delivered ? $now : null,
            'closed_at' => $category->isClosed() ? $now : null,
        ]);
        $original->setRawAttributes($shipment->getAttributes(), true)->unsetRelations();

        return $event;
    }

    private function visible(Shipment $shipment, User $user): bool
    {
        return $this->access->sees($user, $shipment->origin_branch_id)
            || $this->access->sees($user, $shipment->destination_branch_id)
            || $this->access->sees($user, $shipment->current_branch_id);
    }

    private function label(string $code): string
    {
        return $this->statuses()->get($code)->label ?? $code;
    }
}
