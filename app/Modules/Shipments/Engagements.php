<?php

namespace App\Modules\Shipments;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Support\Facades\DB;

/**
 * Whether a shipment is on an open run, in an open bag, on a manifest or with another carrier. There
 * its status follows from scans, so nobody may change it by hand.
 */
class Engagements
{
    /** @return array{0: string, 1: string}|null kind and number */
    public static function of(Shipment $shipment): ?array
    {
        $pieces = fn () => DB::table('shipment_pieces')->where('shipment_id', $shipment->id)->select('id');
        $run = DB::table('run_stops as s')->join('runs as r', 'r.id', '=', 's.run_id')->where('s.open_shipment', $shipment->id)->value('r.number');

        if ($run !== null) {
            return ['run', $run];
        }

        if (($carrier = self::carrier($shipment)) !== null) {
            return ['carrier', $carrier];
        }

        $manifest = DB::table('manifest_items as i')->join('manifests as m', 'm.id', '=', 'i.manifest_id')->whereIn('i.open_piece', $pieces())->value('m.number');

        if ($manifest !== null) {
            return ['manifest', $manifest];
        }

        $bag = DB::table('bag_items as i')->join('bags as b', 'b.id', '=', 'i.bag_id')->whereIn('i.open_piece', $pieces())->value('b.number');

        return $bag === null ? null : ['bag', $bag];
    }

    /** @return string|null name of the carrier account that has it */
    public static function carrier(Shipment $shipment): ?string
    {
        return DB::table('carrier_shipments as h')->join('carrier_accounts as a', 'a.id', '=', 'h.account_id')->where('h.open_shipment', $shipment->id)->value('a.name');
    }

    public static function assertFree(Shipment $shipment): void
    {
        $found = self::of($shipment);

        if ($found !== null) {
            throw new DomainRuleViolation(__(match ($found[0]) {
                'run' => ':parcel is on the run :number. Record the result there, or take it off the run.',
                'carrier' => ':parcel is with :number. Its status follows from there. Cancel it there or take it back first.',
                'manifest' => ':parcel is on the manifest :number. Receive it there, or take it off.',
                default => ':parcel is in the bag :number. Take it out of the bag first.',
            }, ['parcel' => $shipment->tracking_no, 'number' => $found[1]]));
        }
    }
}
