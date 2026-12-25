<?php

namespace App\Modules\Shipments\Http;

use App\Modules\Branches\BranchAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\CounterDesk;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingController
{
    public function __construct(private readonly BranchAccess $access) {}

    public function create(Request $request): View
    {
        return $this->form($request, false);
    }

    public function counter(Request $request): View
    {
        return $this->form($request, true);
    }

    public function quote(Request $request, BookingForm $form, BookingCatalogue $catalogue): JsonResponse
    {
        return $form->quote($request, Booker::of($request->user()), $catalogue);
    }

    public function store(Request $request, ShipmentBooker $booker, CounterDesk $desk): JsonResponse
    {
        $counter = $request->boolean('counter');
        $input = $request->validate([...BookingRules::rules(), 'operation_id' => ['required', 'uuid']], BookingRules::messages(), BookingRules::names());
        /** @var User $user */
        $user = $request->user();
        $shipment = $counter ? $desk->accept($input, $user, $input['operation_id']) : $booker->book($input, $user, 'panel', $input['operation_id']);
        $request->session()->flash('status', __('Booked :number.', ['number' => $shipment->tracking_no]));

        return response()->json(['url' => route('tenant.shipments.show', $shipment)], 201);
    }

    private function form(Request $request, bool $counter): View
    {
        /** @var User $user */
        $user = $request->user();
        $catalogue = app(BookingCatalogue::class);
        $form = app(BookingForm::class);
        $workplaces = $this->access->workplaces($user);
        $again = $request->query('again') ? Shipment::query()->visibleTo($user)->with(['pieces', 'merchant', 'service', 'parcelCategory', 'origin', 'destination'])->where('ulid', $request->query('again'))->first() : null;

        return view('tenant.shipments.book', [
            'counter' => $counter,
            'ready' => $workplaces->isNotEmpty() && $catalogue->services->isNotEmpty(),
            'hasRates' => $catalogue->prices->versionsFor(null, $catalogue->tenant->currency) !== [],
            'props' => $form->staff(Booker::of($user), $workplaces, ['store' => route('tenant.shipments.store'), 'quote' => route('tenant.shipments.quote')], $counter, $again),
        ]);
    }
}
