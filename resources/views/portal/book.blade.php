<x-layouts.panel :title="__('Book a shipment')">
    <x-page-head :title="__('Book a shipment')" />
    @if ($ready)<div id="booking" data-props="{{ json_encode($props) }}"></div>@push('scripts')<x-script-texts />@vite('resources/js/booking.js')@endpush
    @else<section class="panel"><x-empty icon="pause-circle" :title="__('Online booking is closed at the moment')"><p>{{ __('Please contact us, and we will book your shipment for you.') }}</p></x-empty></section>@endif
</x-layouts.panel>
