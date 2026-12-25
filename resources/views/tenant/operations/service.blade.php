@php $title = $service->exists ? $service->name : __('Add a service'); $may = auth()->user()->hasPermission('operations.manage'); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.operations.services')" :back-label="__('Services and rates')" />
    <div class="split even">
        <section class="panel"><div class="panel-head"><h2>{{ __('Service') }}</h2></div><x-form :action="$service->exists ? route('tenant.operations.service.update', $service) : route('tenant.operations.service.store')" :method="$service->exists ? 'put' : 'post'" scope="service"><fieldset @disabled(! $may)><div class="panel-body">
            <div class="row g-3"><div class="col-sm-4"><x-field name="code" label="Code" :value="$service->code" /></div><div class="col-sm-8"><x-field name="name" label="Name" :value="$service->name" /></div></div>
            <x-field name="scope" label="Used for" :options="array_map(__(...), \App\Modules\Shipments\Models\ServiceType::SCOPES)" :value="$service->scope" />
            <x-field name="transit_hours" type="number" label="Delivery time" :value="$service->transit_hours" append="h" hint="Counted from booking, or from the pickup time. It sets the expected delivery." min="1" />
            <x-field name="volumetric_divisor" type="number" label="Volumetric divisor" :value="$service->volumetric_divisor" hint="Length × width × height in cm, divided by this, gives kg. 5000 is common for air, 4000 for road." />
            <x-switch name="is_priority" label="Priority" hint="Its parcels come first on the dispatch board and on runs." :checked="$service->is_priority" />
            <x-switch name="is_active" label="In use" :checked="$service->is_active" />
        </div>@if ($may)<div class="panel-foot"><button class="btn btn-primary">{{ $service->exists ? __('Save service') : __('Add service') }}</button></div>@endif</fieldset></x-form></section>
        <div class="stack">
            @if ($service->exists)@foreach (['domestic' => 'Domestic rates', 'international' => 'International rates'] as $scope => $label)@continue(! $service->serves($scope))
                @php $rows = old('_scope') === $scope ? old('slabs', []) : $rates->get($scope, collect())->map->only(['weight_to', 'amount', 'per_extra_kg'])->values()->all(); @endphp
                <section class="panel"><div class="panel-head"><h2>{{ __($label) }} <span class="soft fw-normal">{{ $currency }}</span></h2>@if ($may)<button type="button" class="btn btn-sm btn-plain" data-row-add="{{ $scope }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Add a price') }}</button>@endif</div>
                    <x-form :action="route('tenant.operations.rates.update', [$service, $scope])" method="put" :scope="$scope"><fieldset @disabled(! $may)><div class="panel-body">
                        <p class="soft">{{ __('Leave the weight empty in the last row for everything heavier. For one flat price, use only that row.') }}</p>
                        <div data-rows="{{ $scope }}">@foreach ($rows as $i => $row)@include('tenant.operations._slab-row')@endforeach</div>
                        @if ($rows === [])<p class="m-0" data-rows-empty="{{ $scope }}">{{ __('No prices yet. Until you add one, a freight price must be typed at each booking.') }}</p>@endif
                        <template id="{{ $scope }}-row">@include('tenant.operations._slab-row', ['i' => '__i__', 'row' => []])</template>
                    </div>@if ($may)<div class="panel-foot"><button class="btn btn-primary">{{ __('Save rates') }}</button></div>@endif</fieldset></x-form></section>
            @endforeach
            @else<div class="notice"><i class="bi bi-info-circle" aria-hidden="true"></i><p>{{ __('Add the service first. Its rates appear here.') }}</p></div>@endif
        </div>
    </div>
</x-layouts.panel>
