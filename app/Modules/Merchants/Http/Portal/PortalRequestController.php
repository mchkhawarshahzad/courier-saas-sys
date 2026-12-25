<?php

namespace App\Modules\Merchants\Http\Portal;

use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\Models\Address;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Pickups, cancellations and returns, asked for by the merchant. */
class PortalRequestController
{
    public function __construct(private readonly MerchantRequests $requests) {}

    public function index(Request $request): View
    {
        return view('portal.requests.index', ['requests' => ShipmentRequest::query()->visibleTo($request->user())->with(['shipments', 'address', 'user'])->latest('id')->paginate(20)]);
    }

    public function create(Request $request, string $kind, TenantContext $context): View
    {
        $user = $request->user();
        $chosen = is_string($request->query('s')) ? Shipment::query()->visibleTo($user)->where('ulid', $request->query('s'))->first() : null;
        abort_if($kind !== 'pickup' && $chosen === null, 404);

        return view('portal.requests.create', [
            'kind' => $kind, 'chosen' => $chosen, 'mayAsk' => $user->merchant->status === MerchantStatus::Active,
            'places' => Address::query()->ownedBy($user)->places()->get()->mapWithKeys(fn (Address $a) => [$a->ulid => $a->title().' · '.$a->oneLine()]),
            'waiting' => $kind === 'pickup' ? Shipment::query()->visibleTo($user)->where('category', StatusCategory::Booked)
                ->whereNotIn('id', ShipmentRequest::query()->where('kind', 'pickup')->whereIn('status', ['open', 'accepted'])->join('shipment_request_items as i', 'i.shipment_request_id', '=', 'shipment_requests.id')->select('i.shipment_id'))
                ->latest('id')->limit(200)->get() : collect(),
            'today' => now($context->tenantOrFail()->timezone)->toDateString(),
        ]);
    }

    public function store(Request $request, string $kind, TenantContext $context): RedirectResponse
    {
        abort_unless($request->user()->merchant->status === MerchantStatus::Active, 403);
        $pickup = $kind === 'pickup';
        $data = $request->validate([
            'shipments' => [Rule::requiredIf(! $pickup), 'array', 'max:200'], 'shipments.*' => ['string', 'size:26', 'distinct'],
            'address' => [Rule::requiredIf($pickup), 'nullable', 'string', 'size:26'],
            'wanted_date' => [Rule::requiredIf($pickup), 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.now($context->tenantOrFail()->timezone)->toDateString()],
            'wanted_window' => ['nullable', Rule::in(Shipment::PICKUP_WINDOWS)], 'parcels' => ['nullable', 'integer', 'min:1', 'max:5000', Rule::requiredIf($pickup && blank($request->input('shipments')))],
            'reason' => [Rule::requiredIf(! $pickup), 'nullable', 'string', 'max:300'],
        ], ['wanted_date.after_or_equal' => __('Choose today or a later day.'), 'parcels.required' => __('Say how many parcels, or select shipments.')], ['wanted_date' => __('pickup date'), 'reason' => __('reason'), 'address' => __('address')]);
        $this->requests->ask($request->user(), $kind, $data['shipments'] ?? [], $data);

        return redirect()->route('tenant.portal.requests.index')->with('status', __('Your request is sent. We answer by email.'));
    }

    public function withdraw(ShipmentRequest $merchantRequest): RedirectResponse
    {
        $this->requests->withdraw($merchantRequest);

        return back()->with('status', __('Request withdrawn.'));
    }
}
