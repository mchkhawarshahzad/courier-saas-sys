<?php

namespace App\Modules\Merchants\Http\Portal;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\AddressBook;
use App\Modules\Merchants\Models\Address;
use App\Modules\Shipments\Booker;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Http\BookingForm;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Ramsey\Uuid\Uuid;

class PortalBookingController
{
    public const MAX_ROWS = 100;

    public function create(Request $request, BookingForm $form, BookingCatalogue $catalogue): View
    {
        return view('portal.book', [
            'ready' => $catalogue->acceptsOnline() && $catalogue->services->isNotEmpty() && $catalogue->branches->isNotEmpty(),
            'props' => $form->online(Booker::of($request->user()), ['store' => route('tenant.portal.book.store'), 'quote' => route('tenant.portal.book.quote'), 'recipients' => route('tenant.portal.recipients.search')], $request),
        ]);
    }

    public function quote(Request $request, BookingForm $form, BookingCatalogue $catalogue): JsonResponse
    {
        return $form->quote($request, Booker::of($request->user()), $catalogue);
    }

    public function store(Request $request, ShipmentBooker $shipments, AddressBook $book): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $input = BookingForm::validated($request, $user);
        $shipment = $shipments->book($input, $user, 'portal', $input['operation_id']);

        if ($request->boolean('remember')) {
            $book->remember($user, $input['receiver']);
        }

        $request->session()->flash('status', __('Booked :number.', ['number' => $shipment->tracking_no]));

        return response()->json(['url' => route('tenant.portal.shipments.show', $shipment)], 201);
    }

    public function bulk(Request $request, BookingForm $form, BookingCatalogue $catalogue): View
    {
        $props = $form->online(Booker::of($request->user()), ['store' => route('tenant.portal.bulk.store'), 'recipients' => route('tenant.portal.recipients.search')], $request);

        return view('portal.bulk', [
            'ready' => $catalogue->acceptsOnline() && $catalogue->services->isNotEmpty() && $catalogue->branches->isNotEmpty(),
            'props' => [...array_intersect_key($props, array_flip(['operationId', 'urls', 'currency', 'services', 'payments', 'places', 'countries', 'windows', 'today'])), 'max' => self::MAX_ROWS, 'country' => $catalogue->tenant->country, 'initial' => array_intersect_key($props['initial'], array_flip(['address', 'service', 'payment_method']))],
        ]);
    }

    /** Many parcels from one address. Either every row is booked or none is. */
    public function storeBulk(Request $request, ShipmentBooker $booker, BookingCatalogue $catalogue): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $shared = $request->validate([
            'operation_id' => ['required', 'uuid'], 'address' => ['required', 'string', 'size:26'], 'service' => ['required', 'string', 'size:26'],
            'payment_method' => ['required', Rule::in(array_keys(Shipment::PAYMENT))], 'pickup_date' => BookingRules::rules()['pickup_date'], 'pickup_window' => BookingRules::rules()['pickup_window'],
            'rows' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_ROWS], 'rows.*' => ['array'],
        ], ['address.required' => __('Choose the address where we collect.')]);
        $place = Address::query()->ownedBy($user)->places()->where('ulid', $shared['address'])->first() ?? throw new DomainRuleViolation(__('Choose the address where we collect.'));
        $actor = Booker::of($user);
        $prepared = $errors = [];

        foreach ($shared['rows'] as $i => $row) {
            $get = fn (string $key) => is_string($row[$key] ?? null) && trim($row[$key]) !== '' ? trim($row[$key]) : null;
            $input = [
                ...collect($shared)->only(['service', 'payment_method', 'pickup_date', 'pickup_window'])->all(), 'sender' => $place->contact(), 'address_id' => $place->id,
                'receiver' => ['name' => $get('name'), 'company' => null, 'phone' => $get('phone'), 'email' => null, 'line1' => $get('line1'), 'line2' => null, 'city' => $get('city'), 'state' => null, 'postal_code' => $get('postal_code'), 'country' => $get('country') ?? $catalogue->tenant->country],
                'order_ref' => $get('order_ref'), 'cod_amount' => $get('cod_amount'), 'pieces' => [['weight' => $get('weight'), 'length' => null, 'width' => null, 'height' => null, 'contents' => $get('contents')]],
            ];
            $validator = Validator::make($input, BookingRules::online(), BookingRules::messages(), BookingRules::names());

            if ($validator->fails()) {
                foreach ($validator->errors()->messages() as $key => $messages) {
                    $errors['rows.'.$i.'.'.str_replace(['receiver.', 'pieces.0.'], '', $key)] = $messages;
                }

                continue;
            }

            try {
                $prepared[Uuid::uuid5($shared['operation_id'], (string) $i)->toString()] = $booker->prepare($input, $actor, $catalogue);
            } catch (DomainRuleViolation $e) {
                $errors["rows.{$i}.name"] = [$e->getMessage()];
            }
        }

        if ($errors !== []) {
            return response()->json(['message' => __('Nothing is booked yet. Correct the marked rows.'), 'errors' => $errors], 422);
        }

        $booked = $booker->persist($prepared, $actor, 'portal', $catalogue);
        $request->session()->flash('status', trans_choice('{1} 1 shipment booked.|[2,*] :count shipments booked.', count($booked)));

        return response()->json(['url' => route('tenant.portal.shipments.index'), 'labels' => route('tenant.portal.shipments.print', ['document' => 'labels', 's' => array_values(array_map(fn (Shipment $s) => $s->ulid, $booked))])], 201);
    }
}
