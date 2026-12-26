<?php

namespace App\Modules\Returns;

use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives some pieces of a shipment their own number, so they can go another way.
 * The labels on the pieces stay valid. The price stays with the first shipment.
 */
class Splitter
{
    public function __construct(private readonly TenantContext $context) {}

    /** @param  Collection<int, ShipmentPiece>  $pieces  some, not all, of the shipment. The caller holds the lock. */
    public function split(Shipment $shipment, Collection $pieces, User $user): Shipment
    {
        $n = Shipment::query()->where('parent_id', $shipment->id)->where('relation', 'part')->count() + 1;
        $weight = (string) $pieces->reduce(fn (BigDecimal $sum, ShipmentPiece $p) => $sum->plus($p->weight), BigDecimal::zero());
        $copy = collect($shipment->getRawOriginal())->except(['id', 'created_at', 'updated_at'])->all();
        $id = DB::table('shipments')->insertGetId([
            ...$copy, 'ulid' => (string) Str::ulid(), 'tracking_no' => "{$shipment->tracking_no}-R{$n}", 'awb_no' => "{$shipment->awb_no}-R{$n}", 'source' => 'return',
            'parent_id' => $shipment->id, 'relation' => 'part', 'piece_count' => $pieces->count(), 'actual_weight' => $weight, 'volumetric_weight' => 0, 'chargeable_weight' => $weight,
            'declared_value' => 0, 'is_insured' => false, 'cod_amount' => 0, 'total_amount' => 0, 'is_reserved' => false, 'booked_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        ShipmentPiece::query()->whereIn('id', $pieces->pluck('id'))->update(['shipment_id' => $id]);
        $shipment->update(['piece_count' => $shipment->piece_count - $pieces->count()]);
        $child = Shipment::query()->where('tenant_id', $this->context->idOrFail())->findOrFail($id);

        foreach ([[$child, __('Taken from :number', ['number' => $shipment->tracking_no])], [$shipment, trans_choice('{1} 1 piece continues as :number|[2,*] :count pieces continue as :number', $pieces->count(), ['number' => $child->tracking_no])]] as [$s, $text]) {
            ShipmentEvent::create([
                'shipment_id' => $s->id, 'kind' => 'split', 'from_status' => $s->status, 'to_status' => $s->status, 'category' => $s->category, 'branch_id' => $s->current_branch_id,
                'user_id' => $user->id, 'actor_name' => $user->name, 'remarks' => $text, 'is_public' => false, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now(),
            ]);
        }

        $shipment->unsetRelation('pieces');

        return $child;
    }
}
