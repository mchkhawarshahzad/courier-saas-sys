<?php

namespace App\Modules\Shipments\Http;

use App\Modules\Branches\Models\Branch;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\ParcelCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Shipments\Models\ShippingSettings;
use App\Modules\Shipments\OperationsSettings;
use App\Modules\Shipments\StatusMachine;
use App\Modules\Shipments\TrackingNumbers;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Services, rates, charges, number formats and statuses. */
class OperationsController
{
    public function __construct(private readonly OperationsSettings $settings, private readonly TenantContext $context) {}

    public function services(): View
    {
        return view('tenant.operations.services', [
            'services' => ServiceType::query()->orderByDesc('is_active')->orderBy('transit_hours')->get(),
            'rates' => $this->settings->rates()->groupBy('service_type_id'),
            'categories' => ParcelCategory::query()->orderBy('id')->get(),
            'currency' => $this->context->tenantOrFail()->currency,
        ]);
    }

    public function service(?ServiceType $service = null): View
    {
        $service ??= new ServiceType;

        return view('tenant.operations.service', [
            'service' => $service, 'currency' => $this->context->tenantOrFail()->currency,
            'rates' => $service->exists ? $this->settings->rates()->where('service_type_id', $service->id)->groupBy('scope') : collect(),
        ]);
    }

    public function storeService(Request $request): RedirectResponse
    {
        $service = $this->settings->saveService(new ServiceType, $this->serviceData($request, null));

        return redirect()->route('tenant.operations.service', $service)->with('status', __('Service added. Now set its rates.'));
    }

    public function updateService(Request $request, ServiceType $service): RedirectResponse
    {
        $this->settings->saveService($service, $this->serviceData($request, $service));

        return back()->with('status', __(':name saved.', ['name' => $service->name]));
    }

    public function rates(Request $request, ServiceType $service, string $scope): RedirectResponse
    {
        $amount = 'regex:/^\d{1,13}(\.\d{1,4})?\z/';
        $data = $request->validate([
            'slabs' => ['nullable', 'array', 'max:60'],
            'slabs.*.weight_to' => ['nullable', 'string', 'regex:/^(?!0+(\.0+)?\z)\d{1,5}(\.\d{1,3})?\z/'],
            'slabs.*.amount' => ['required', 'string', $amount],
            'slabs.*.per_extra_kg' => ['nullable', 'string', $amount],
        ], ['regex' => __('The :attribute is not valid.')], ['slabs.*.weight_to' => __('weight'), 'slabs.*.amount' => __('price'), 'slabs.*.per_extra_kg' => __('price per extra kg')]);
        $this->settings->saveRates($service, $scope, array_values($data['slabs'] ?? []));

        return back()->with('status', __('Rates saved. Shipments already booked keep their price.'));
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('parcel_categories')->where('tenant_id', $this->context->idOrFail())]]);
        $this->settings->addCategory($data['name']);

        return back()->with('status', __('Category added.'));
    }

    public function updateCategory(Request $request, ParcelCategory $category): RedirectResponse
    {
        $this->settings->setCategoryActive($category, (bool) $request->validate(['active' => ['required', 'boolean']])['active']);

        return back()->with('status', __(':name saved.', ['name' => $category->name]));
    }

    public function charges(): View
    {
        return view('tenant.operations.charges', [
            'settings' => $settings = ShippingSettings::current(), 'currency' => $this->context->tenantOrFail()->currency,
            'branches' => $branches = Branch::query()->where('is_active', true)->orderBy('name')->get(), 'online' => $branches->firstWhere('id', $settings->online_branch_id)?->ulid,
        ]);
    }

    public function updateCharges(Request $request): RedirectResponse
    {
        $percent = ['required', 'string', 'regex:/^(100(\.0{1,4})?|\d{1,2}(\.\d{1,4})?)\z/'];
        $data = $request->validate([
            'online_branch' => ['nullable', 'string', 'size:26'],
            'weight_step' => ['required', Rule::in(['0.100', '0.250', '0.500', '1.000'])],
            'fuel_percent' => $percent, 'insurance_percent' => $percent, 'cod_fee_percent' => $percent, 'tax_percent' => $percent,
            'cod_fee_minimum' => ['required', 'string', 'regex:/^\d{1,13}(\.\d{1,4})?\z/'],
            'tax_name' => ['required', 'string', 'max:30'],
        ], ['regex' => __('The :attribute is not valid.')]);
        $branch = ($data['online_branch'] ?? null) ? Branch::query()->where('is_active', true)->where('ulid', $data['online_branch'])->firstOrFail()->id : null;
        $this->settings->saveSettings([...collect($data)->except('online_branch')->all(), 'online_branch_id' => $branch]);

        return back()->with('status', __('Charges saved. Shipments already booked keep their price.'));
    }

    public function numbers(): View
    {
        $settings = ShippingSettings::current();

        return view('tenant.operations.numbers', [
            'settings' => $settings,
            'examples' => array_map(fn ($p) => TrackingNumbers::format($p, 4821, 'HQ', now($this->context->tenantOrFail()->timezone)), ['tracking_pattern' => $settings->tracking_pattern, 'awb_pattern' => $settings->awb_pattern]),
        ]);
    }

    public function updateNumbers(Request $request): RedirectResponse
    {
        $request->merge(array_map(fn ($v) => strtoupper(trim((string) $v)), $request->only(['tracking_pattern', 'awb_pattern'])));
        $pattern = ['required', 'string', 'max:60', function (string $attribute, mixed $value, callable $fail) {
            if (! TrackingNumbers::isValidPattern((string) $value)) {
                $fail(__('Use one {SEQ:n} with n from 4 to 12, the other parts listed below, and up to 12 letters, digits or dashes of your own.'));
            }
        }];
        $this->settings->saveSettings($request->validate(['tracking_pattern' => $pattern, 'awb_pattern' => $pattern]));

        return back()->with('status', __('Number formats saved. New shipments use them.'));
    }

    public function statuses(StatusMachine $machine): View
    {
        return view('tenant.operations.statuses', ['statuses' => $machine->statuses(), 'steps' => $this->settings->steps()]);
    }

    public function status(StatusMachine $machine, ?ShipmentStatus $status = null): View
    {
        $status ??= new ShipmentStatus(['is_public' => true, 'permission' => 'shipments.handle', 'category' => StatusCategory::Facility]);

        return view('tenant.operations.status', [
            'status' => $status, 'statuses' => $machine->statuses(),
            'steps' => $status->exists ? $this->settings->steps()->get($status->code, collect())->pluck('same_branch_only', 'to_status')->all() : [],
        ]);
    }

    public function storeStatus(Request $request): RedirectResponse
    {
        $status = $this->settings->saveStatus(new ShipmentStatus, $this->statusData($request, null), $this->stepData($request));

        return redirect()->route('tenant.operations.statuses')->with('status', __(':name added.', ['name' => $status->label]));
    }

    public function updateStatus(Request $request, ShipmentStatus $status): RedirectResponse
    {
        $this->settings->saveStatus($status, $this->statusData($request, $status), $this->stepData($request));

        return redirect()->route('tenant.operations.statuses')->with('status', __(':name saved.', ['name' => $status->label]));
    }

    public function destroyStatus(ShipmentStatus $status): RedirectResponse
    {
        $this->settings->deleteStatus($status);

        return redirect()->route('tenant.operations.statuses')->with('status', __(':name deleted.', ['name' => $status->label]));
    }

    /** @return array<string, mixed> */
    private function serviceData(Request $request, ?ServiceType $service): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        return [...$request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Z0-9-]{2,12}\z/', Rule::unique('service_types')->ignore($service?->id)->where('tenant_id', $this->context->idOrFail())],
            'name' => ['required', 'string', 'max:80'],
            'scope' => ['required', Rule::in(array_keys(ServiceType::SCOPES))],
            'transit_hours' => ['required', 'integer', 'between:1,2160'],
            'volumetric_divisor' => ['required', 'integer', 'between:1000,10000'],
        ], ['code.regex' => __('Use 2 to 12 letters, digits or dashes.')], ['transit_hours' => __('delivery time'), 'scope' => __('used for')]), 'is_active' => $request->boolean('is_active'), 'is_priority' => $request->boolean('is_priority')];
    }

    /** @return array<string, mixed> */
    private function statusData(Request $request, ?ShipmentStatus $status): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60', Rule::unique('shipment_statuses')->ignore($status?->id)->where('tenant_id', $this->context->idOrFail())],
            'public_label' => ['required', 'string', 'max:60'],
            'permission' => ['required', Rule::in(ShipmentStatus::PERMISSIONS)],
            'category' => $status ? ['prohibited'] : ['required', Rule::enum(StatusCategory::class)->except([StatusCategory::Booked])],
        ]);

        return [...$data, 'is_public' => $request->boolean('is_public'), 'needs_remarks' => $request->boolean('needs_remarks')];
    }

    /** @return array{next: array<string, string>, before: list<string>} */
    private function stepData(Request $request): array
    {
        $data = $request->validate([
            'next' => ['nullable', 'array'], 'next.*' => ['nullable', Rule::in(['yes', 'same'])],
            'before' => ['nullable', 'array'], 'before.*' => ['string', 'max:40'],
        ]);

        return ['next' => array_filter($data['next'] ?? []), 'before' => array_values($data['before'] ?? [])];
    }
}
