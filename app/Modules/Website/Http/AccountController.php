<?php

namespace App\Modules\Website\Http;

use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentFilters;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** What a customer sees after signing in on the website. */
class AccountController
{
    public function index(Request $request, StatusMachine $machine): View
    {
        $filters = array_filter($request->validate(['q' => ['nullable', 'string', 'max:100']]));

        return view('account.shipments', [
            'shipments' => ShipmentFilters::query($filters, $request->user())->with('service')->latest('id')->paginate(15)->withQueryString(),
            'filters' => $filters, 'statuses' => $machine->statuses(),
        ]);
    }

    public function show(Shipment $shipment, StatusMachine $machine): View
    {
        return view('account.shipment', [
            's' => $shipment->load(['pieces', 'service', 'parcelCategory', 'charges', 'events' => fn ($q) => $q->where('is_public', true)->with('branch')]), 'statuses' => $machine->statuses(),
        ]);
    }
}
