<?php

namespace App\Modules\Merchants\Http\Portal;

use App\Modules\Finance\Http\MerchantAccountController;
use App\Modules\Finance\Ledger;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantDocument;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Reports\ReportFilters;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentFilters;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Overview, shipments and search of the merchant portal. */
class PortalController
{
    public function dashboard(Request $request, StatusMachine $machine, TenantContext $context): View
    {
        /** @var User $user */
        $user = $request->user();
        $merchant = $user->merchant;
        $sees = $user->hasPermission('portal.shipments');

        if ($merchant->status !== MerchantStatus::Active) {
            return view('portal.waiting', ['merchant' => $merchant, 'documents' => $merchant->documents()->get(), 'mayUpload' => $user->hasPermission('portal.profile')]);
        }

        $filters = ReportFilters::make($user, []);
        $groups = StatusCategory::groups();
        $counts = $sees ? Shipment::query()->visibleTo($user)->whereNull('closed_at')->toBase()->selectRaw('category, COUNT(*) AS n')->groupBy('category')->pluck('n', 'category') : collect();
        $zone = $context->tenantOrFail()->timezone;

        return view('portal.dashboard', [
            'merchant' => $merchant, 'sees' => $sees, 'statuses' => $machine->statuses(),
            'open' => (int) $counts->sum(),
            'stages' => collect($groups)->map(fn ($g, $key) => ['label' => $g['label'], 'count' => (int) $counts->only(array_map(fn ($c) => $c->value, $g['categories']))->sum(), 'url' => route('tenant.portal.shipments.index', ['group' => $key])])->filter(fn ($g) => $g['count'] > 0),
            'today' => $sees ? Shipment::query()->visibleTo($user)->where('shipments.created_at', '>=', now($zone)->startOfDay()->utc())->count() : 0,
            'delivered' => $sees ? $filters->during($filters->shipments(), 'shipments.delivered_at')->count() : 0,
            'late' => $sees ? Shipment::query()->visibleTo($user)->delayed()->count() : 0,
            'failed' => $sees ? Shipment::query()->visibleTo($user)->where('category', StatusCategory::Failed)->count() : 0,
            'balances' => $user->hasPermission('portal.finance') ? MerchantAccountController::balances(app(Ledger::class), $merchant, $merchant->currency ?? $merchant->tenant->currency) : null,
            'latest' => $sees ? Shipment::query()->visibleTo($user)->latest('id')->limit(8)->get() : collect(),
            'requests' => $user->hasPermission('portal.requests') ? ShipmentRequest::query()->visibleTo($user)->whereIn('status', ['open', 'accepted'])->latest('id')->limit(5)->get() : collect(),
        ]);
    }

    public function shipments(Request $request, StatusMachine $machine): View
    {
        /** @var User $user */
        $user = $request->user();
        $filters = array_filter($request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'group' => ['nullable', Rule::in(array_keys(StatusCategory::groups()))], 'service' => ['nullable', 'string', 'max:26'],
            'alert' => ['nullable', Rule::in(['delayed', 'failed'])], 'cod' => ['nullable', Rule::in(['1'])], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]));

        return view('portal.shipments.index', [
            'filters' => $filters, 'statuses' => $machine->statuses(), 'services' => ServiceType::query()->orderBy('name')->get(),
            'shipments' => ShipmentFilters::query($filters, $user)->with('service')->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function show(Request $request, Shipment $shipment, StatusMachine $machine): View
    {
        return view('portal.shipments.show', [
            's' => $shipment->load(['pieces', 'service', 'parcelCategory', 'charges', 'bookedBy', 'events' => fn ($q) => $q->where('is_public', true)->with('branch')]),
            'statuses' => $machine->statuses(),
            'requests' => $request->user()->hasPermission('portal.requests') ? ShipmentRequest::query()->visibleTo($request->user())->whereHas('shipments', fn ($q) => $q->whereKey($shipment->id))->latest('id')->get() : collect(),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q'));

        return response()->json(mb_strlen($term) < 2 ? [] : ShipmentFilters::query(['q' => mb_substr($term, 0, 100)], $request->user())->latest('id')->limit(10)->get()
            ->map(fn (Shipment $s) => ['label' => $s->tracking_no, 'hint' => $s->receiver_name.', '.$s->receiver_city, 'url' => route('tenant.portal.shipments.show', $s)]));
    }

    /** @return array<string, string> what still has to be sent in */
    public static function missing(Merchant $merchant): array
    {
        return array_map(__(...), array_diff_key(array_intersect_key(MerchantDocument::TYPES, ['registration' => 1, 'identity' => 1]), $merchant->documents()->where('status', '!=', 'rejected')->pluck('id', 'type')->all()));
    }
}
