<?php

namespace App\Modules\Shipments;

use App\Core\Support\Moment;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\CustodyEvent;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only code that changes who holds a piece. Every change adds a row that
 * starts with the holder the row before ended with. Callers hold a lock on the shipment.
 */
class Custody
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  Collection<int, ShipmentPiece>|null  $pieces  null means every piece that is not lost
     * @param  array{position?: ?array{0: float|string, 1: float|string}, note?: ?string}  $details
     */
    public function give(Shipment $shipment, Holder $to, string $cause, ?User $user, ?Collection $pieces = null, array $details = []): void
    {
        $ids = $pieces?->pluck('id')->all();
        $rows = ShipmentPiece::query()->where('shipment_id', $shipment->id)->lockForUpdate()->orderBy('id')->get()
            ->filter(fn (ShipmentPiece $p) => $ids === null ? $p->holder_type !== 'lost' || $to->type === 'lost' : in_array($p->id, $ids, true))
            ->reject(fn (ShipmentPiece $p) => $p->holder_type === $to->type && (int) $p->holder_id === (int) $to->id);

        if ($rows->isEmpty()) {
            return;
        }

        $names = $this->last($rows->modelKeys())->map->to_name;
        [$lat, $lng] = $details['position'] ?? [null, null];
        $now = Moment::now();
        CustodyEvent::query()->insert($rows->map(fn (ShipmentPiece $p) => [
            'tenant_id' => $this->context->idOrFail(), 'shipment_id' => $shipment->id, 'piece_id' => $p->id,
            'from_type' => $p->holder_type, 'from_id' => $p->holder_id, 'from_name' => $names[$p->id] ?? null,
            'to_type' => $to->type, 'to_id' => $to->id, 'to_name' => mb_substr($to->name, 0, 191), 'cause' => $cause,
            'user_id' => $user?->id, 'actor_name' => $user?->name, 'note' => $details['note'] ?? null, 'latitude' => $lat, 'longitude' => $lng, 'occurred_at' => $now,
        ])->values()->all());
        ShipmentPiece::query()->whereIn('id', $rows->modelKeys())->update(['holder_type' => $to->type, 'holder_id' => $to->id]);
        $shipment->unsetRelation('pieces');
    }

    /**
     * Keeps custody in step with a status, however the status was changed.
     *
     * @param  array<string, mixed>  $details
     */
    public function follow(Shipment $shipment, string $code, StatusCategory $category, ?Branch $branch, User $user, ?Holder $holder, string $cause, array $details = []): void
    {
        $first = fn () => ShipmentPiece::query()->where('shipment_id', $shipment->id)->where('holder_type', '!=', 'lost')->value('holder_type');
        $to = $holder ?? match (true) {
            $code === 'picked_up', $category === StatusCategory::OutForDelivery, $code === 'returning' => Holder::person($user),
            $category === StatusCategory::Facility => $branch ? Holder::branch($branch) : null,
            $category === StatusCategory::Transit => $first() === 'manifest' ? null : Holder::transit(),
            $category === StatusCategory::Delivered => Holder::receiver($shipment, $details['received_by'] ?? null),
            $category === StatusCategory::Returned => Holder::sender($shipment),
            $category === StatusCategory::Lost => Holder::lost(),
            default => null,
        };

        if ($to !== null) {
            $this->give($shipment, $to, $cause, $user, null, ['note' => $details['remarks'] ?? null, 'position' => $details['position'] ?? null]);
        }
    }

    /** A closed shipment is opened again: each piece goes back to who had it before it was closed. */
    public function restore(Shipment $shipment, User $user, string $reason): void
    {
        $pieces = ShipmentPiece::query()->where('shipment_id', $shipment->id)->whereIn('holder_type', ['receiver', 'sender', 'lost'])->get();

        foreach ($pieces as $piece) {
            $last = $this->last([$piece->id])->first();

            if ($last && $last->from_type !== null) {
                $this->give($shipment, Holder::of($last->from_type, $last->from_id, (string) $last->from_name), 'correction', $user, collect([$piece]), ['note' => $reason]);
            }
        }
    }

    /**
     * The first entry for new pieces.
     *
     * @param  list<int>  $shipmentIds
     */
    public function start(array $shipmentIds, ?int $userId, string $actor): void
    {
        foreach (array_chunk($shipmentIds, 1000) as $chunk) {
            DB::table('custody_events')->insertUsing(
                ['tenant_id', 'shipment_id', 'piece_id', 'to_type', 'to_name', 'cause', 'user_id', 'actor_name', 'occurred_at'],
                DB::table('shipment_pieces as p')->join('shipments as s', 's.id', '=', 'p.shipment_id')->whereIn('p.shipment_id', $chunk)->where('p.tenant_id', $this->context->idOrFail())
                    ->selectRaw("p.tenant_id, p.shipment_id, p.id, 'sender', s.sender_name, 'start', ?, ?, ?", [$userId, $actor, now()])
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $pieceIds
     * @return Collection<int, CustodyEvent> the latest entry of each piece, by piece
     */
    public function last(array $pieceIds): Collection
    {
        return CustodyEvent::query()->whereIn('id', CustodyEvent::query()->whereIn('piece_id', $pieceIds)->selectRaw('MAX(id)')->groupBy('piece_id'))->get()->keyBy('piece_id')->toBase();
    }
}
