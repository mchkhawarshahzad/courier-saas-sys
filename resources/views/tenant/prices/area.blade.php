@php $title = $zone->exists ? $zone->name : __('Add an area'); $may = auth()->user()->hasPermission('pricing.manage'); $rows = old('places', $zone->exists ? $zone->places->map->only(['country', 'city', 'postal_prefix'])->all() : [[]]); $countries = \App\Core\Support\Regions::countries(); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.prices.areas')" :back-label="__('Areas')" />
    <section class="panel" style="max-width:900px"><x-form :action="$zone->exists ? route('tenant.prices.area.update', $zone) : route('tenant.prices.area.store')" :method="$zone->exists ? 'put' : 'post'"><fieldset @disabled(! $may)><div class="panel-body">
        <x-field name="name" label="Name" :value="$zone->name" maxlength="80" />
        <h2 class="h6">{{ __('Places') }}</h2><p class="soft">{{ __('Leave the city empty for a whole country. A postcode start narrows it further. Prices in use change with the area.') }}</p>
        @error('places')<div class="invalid-feedback d-block mb-2">{{ $message }}</div>@enderror
        <div data-rows="place">@foreach ($rows as $i => $row)@include('tenant.prices._place-row')@endforeach</div>
        <template id="place-row">@include('tenant.prices._place-row', ['i' => '__i__', 'row' => []])</template>
        <button type="button" class="btn btn-sm btn-plain" data-row-add="place"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Add a place') }}</button>
    </div>@if ($may)<div class="panel-foot"><button class="btn btn-primary">{{ __('Save area') }}</button></div>@endif</fieldset></x-form></section>
</x-layouts.panel>
