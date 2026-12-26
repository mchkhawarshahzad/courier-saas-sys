<x-layouts.panel :title="__('Book many')">
    <x-page-head :title="__('Book many')" :text="__('Up to :max parcels from one address. Either all are booked or none.', ['max' => \App\Modules\Merchants\Http\Portal\PortalBookingController::MAX_ROWS])"><a class="btn btn-plain" href="{{ route('tenant.portal.imports.index') }}">{{ __('More? Import a file') }}</a></x-page-head>
    @if (! $ready)<section class="panel"><x-empty icon="pause-circle" :title="__('Online booking is closed at the moment')"><p>{{ __('Please contact us, and we will book your shipment for you.') }}</p></x-empty></section>
    @elseif ($props['places']->isEmpty())<section class="panel"><x-empty icon="shop" :title="__('Where do we collect?')"><p>{{ __('Save a store or pickup address first.') }}</p>@can('portal.addresses')<a class="btn btn-primary" href="{{ route('tenant.portal.places.create') }}">{{ __('Add an address') }}</a>@endcan</x-empty></section>
    @else<div id="bulk" data-props="{{ json_encode($props) }}"></div>@push('scripts')<x-script-texts />@vite('resources/js/booking.js')@endpush @endif
</x-layouts.panel>
