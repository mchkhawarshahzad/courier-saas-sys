<?php

namespace App\Modules\Shipments\Http;

use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Website\SitePages;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Anyone with a number may see where a parcel is, and nothing about who sent or receives it. */
class TrackingController
{
    public const MAX = 10;

    public function __invoke(Request $request, StatusMachine $machine, SitePages $pages): View
    {
        $text = $request->query('n');
        $numbers = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', strtoupper(is_string($text) ? mb_substr($text, 0, 600) : '')) ?: [], fn ($n) => preg_match('/^[A-Z0-9-]{4,40}\z/', $n))));
        $asked = array_slice($numbers, 0, self::MAX);
        $found = $asked === [] ? collect() : Shipment::query()->whereIn('tracking_no', $asked)
            ->select(['id', 'tenant_id', 'tracking_no', 'status', 'category', 'expected_delivery_at', 'delivered_at', 'closed_at', 'sender_country', 'receiver_country', 'origin_branch_id', 'destination_branch_id'])
            ->with(['origin:id,tenant_id,city,country', 'destination:id,tenant_id,city,country', 'events' => fn ($q) => $q->where('is_public', true)->with('branch:id,tenant_id,city')])->get()->keyBy('tracking_no');

        return $pages->standard('track', ['asked' => $asked, 'found' => $found, 'tooMany' => count($numbers) > self::MAX, 'statuses' => $machine->statuses()]);
    }
}
