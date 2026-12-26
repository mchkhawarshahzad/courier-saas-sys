@php $title = $zone->exists ? $zone->name : __('Add an area'); $home = $branches->firstWhere('id', $zone->branch_id) ?? $branches->first(); $centre = $branches->first(fn ($b) => $b->latitude !== null && (! $zone->exists || $b->id === $zone->branch_id)) ?? $branches->first(fn ($b) => $b->latitude !== null); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :text="__('A parcel belongs to the area when its position lies inside the drawing, or when its postcode or city is listed.')" :back="route('tenant.dispatch.settings')" :back-label="__('Delivery rules and areas')" />
    <x-form :action="$zone->exists ? route('tenant.dispatch.zones.update', $zone) : route('tenant.dispatch.zones.store')" :method="$zone->exists ? 'put' : 'post'"><div class="split">
        <section class="panel overflow-hidden"><div class="panel-head"><h2>{{ __('On the map') }}</h2><div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-plain" data-zone-undo>{{ __('Undo point') }}</button><button type="button" class="btn btn-sm btn-plain" data-zone-clear>{{ __('Clear') }}</button></div></div>
            <div class="map" data-zone-map data-tiles="{{ $tiles }}" data-centre="{{ $centre ? json_encode([(float) $centre->latitude, (float) $centre->longitude]) : '' }}" role="application" aria-label="{{ __('Draw the area: every click adds a corner') }}"></div>
            <input type="hidden" name="polygon" value="{{ old('polygon', json_encode($zone->polygon ?? [])) }}"><p class="panel-body soft small m-0">{{ __('Every click adds a corner. The map is optional: cities and postcodes are enough.') }}</p></section>
        <section class="panel"><div class="panel-body">
            <x-field name="name" label="Name" :value="$zone->name" /><x-field name="branch" label="Branch" :options="$branches->mapWithKeys(fn ($b) => [$b->ulid => $b->title()])" :value="$home?->ulid" />
            <x-field name="cities" type="textarea" label="Cities" hint="One per line, or separated by commas." :value="implode(PHP_EOL, $zone->cities ?? [])" optional />
            <x-field name="postal_codes" type="textarea" label="Postcodes" hint="The beginning is enough: 75 stands for every postcode that starts with 75." :value="implode(PHP_EOL, $zone->postal_codes ?? [])" optional />
            @if ($zone->exists)<x-switch name="is_active" label="In use" :checked="$zone->is_active" />@endif
        </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Save area') }}</button><a class="btn" href="{{ route('tenant.dispatch.settings') }}">{{ __('Cancel') }}</a></div></section>
    </div></x-form>
</x-layouts.panel>
