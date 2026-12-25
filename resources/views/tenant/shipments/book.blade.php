@php $title = $counter ? __('Branch counter') : __('Book a shipment'); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :text="$counter ? __('For parcels handed over now. They are booked and received at your branch in one step.') : __('The parcel is collected or brought in later.')" />
    @if (! $ready)<section class="panel"><x-empty icon="building" :title="__('A branch comes first')"><p>{{ __('Every shipment starts at a branch. You are not assigned to an open branch yet, or there is no service in use.') }}</p>@can('branches.manage')<a class="btn btn-primary" href="{{ route('tenant.branches.create') }}">{{ __('Add a branch') }}</a>@endcan</x-empty></section>
    @else
        @unless ($hasRates)<div class="notice warn mb-3"><i class="bi bi-cash-coin" aria-hidden="true"></i><p>{{ __('No rates are set yet, so a freight price must be typed for each shipment.') }} @can('operations.manage')<a href="{{ route('tenant.operations.services') }}">{{ __('Set rates') }}</a>@endcan</p></div>@endunless
        <div id="booking" data-props="{{ json_encode($props) }}"><p class="soft">{{ __('Loading the form…') }}</p><noscript>{{ __('Booking needs JavaScript.') }}</noscript></div>
    @endif
    @push('scripts')@vite('resources/js/booking.js')@endpush
</x-layouts.panel>
