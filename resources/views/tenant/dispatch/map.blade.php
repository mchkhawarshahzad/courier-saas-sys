<x-layouts.panel :title="__('Live map')">
    <x-page-head :title="__('Live map')" :text="__('Riders on duty, at the place their phone sent last. The rider app sends it during the whole shift, except in breaks. In the browser a phone sends it while the run is open, and with every result.')" :back="route('tenant.dispatch')" :back-label="__('Dispatch board')" />
    <div class="split live-map" data-live-map data-url="{{ route('tenant.dispatch.positions') }}" data-tiles="{{ $tiles }}" data-branches="{{ $branches->toJson() }}">
        <section class="panel overflow-hidden"><div class="map" data-map role="application" aria-label="{{ __('Map of riders') }}"></div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Riders') }}</h2><span class="soft small" data-map-at role="status"></span></div><ul class="log" data-map-list></ul><div class="panel-body soft" data-map-none hidden>{{ __('Nobody is on duty at this moment.') }}</div></section>
    </div>
</x-layouts.panel>
