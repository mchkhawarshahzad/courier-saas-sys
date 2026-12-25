@php $title = $service->exists ? $service->name : __('Add a service'); $may = auth()->user()->hasPermission('operations.manage'); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.operations.services')" :back-label="__('Services')" />
    <div class="split even">
        <section class="panel"><div class="panel-head"><h2>{{ __('Service') }}</h2></div><x-form :action="$service->exists ? route('tenant.operations.service.update', $service) : route('tenant.operations.service.store')" :method="$service->exists ? 'put' : 'post'" scope="service"><fieldset @disabled(! $may)><div class="panel-body">
            <div class="row g-3"><div class="col-sm-4"><x-field name="code" label="Code" :value="$service->code" /></div><div class="col-sm-8"><x-field name="name" label="Name" :value="$service->name" /></div></div>
            <x-field name="scope" label="Used for" :options="array_map(__(...), \App\Modules\Shipments\Models\ServiceType::SCOPES)" :value="$service->scope" />
            <x-field name="transit_hours" type="number" label="Delivery time" :value="$service->transit_hours" append="h" hint="Counted from booking, or from the pickup time. It sets the expected delivery." min="1" />
            <x-field name="volumetric_divisor" type="number" label="Volumetric divisor" :value="$service->volumetric_divisor" hint="Length × width × height in cm, divided by this, gives kg. 5000 is common for air, 4000 for road." />
            <x-switch name="is_priority" label="Priority" hint="Its parcels come first on the dispatch board and on runs." :checked="$service->is_priority" />
            <x-switch name="is_active" label="In use" :checked="$service->is_active" />
        </div>@if ($may)<div class="panel-foot"><button class="btn btn-primary">{{ $service->exists ? __('Save service') : __('Add service') }}</button></div>@endif</fieldset></x-form></section>
        <div class="notice"><i class="bi bi-info-circle" aria-hidden="true"></i><p>{{ __('Prices are set in price lists, so they can change on a day you choose and differ by merchant.') }}</p></div>
    </div>
</x-layouts.panel>
