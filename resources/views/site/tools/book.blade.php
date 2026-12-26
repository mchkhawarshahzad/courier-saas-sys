@isset($shipment)
<div class="w-done"><h2>{{ __('Your shipment is booked') }}</h2><p>{{ __('Tracking number') }}</p><p class="number mono">{{ $shipment->tracking_no }}</p>
    <p>{{ __('Keep this number. Print the label and fix it to the parcel.') }} @if ($shipment->pickup_date){{ __('We collect on') }} {{ $shipment->pickup_date->translatedFormat('j F Y') }} {{ $shipment->pickup_window }}.@else{{ __('Bring the parcel to :branch, or contact us for a pickup.', ['branch' => $shipment->origin->name]) }}@endif</p>
    <div class="d-flex flex-wrap gap-2 my-4"><a class="btn btn-primary" href="{{ $label }}" target="_blank">{{ __('Print label') }}</a><a class="btn btn-plain" href="{{ $site->to('track', ['n' => $shipment->tracking_no]) }}">{{ __('Track it') }}</a><a class="btn btn-plain" href="{{ $site->to('book') }}">{{ __('Book another') }}</a></div>
    <table class="sums num"><tbody>@foreach ($shipment->charges as $c)<tr><th scope="row">{{ \App\Modules\Pricing\Quoter::describe($c->description) }}</th><td>{{ $c->money() }}</td></tr>@endforeach<tr class="total"><th scope="row">{{ __('Total') }}</th><td>{{ $shipment->money('total_amount') }}</td></tr></tbody></table>
    <p class="soft mt-3">{{ __(\App\Modules\Shipments\Models\Shipment::PAYMENT[$shipment->payment_method]) }}. {{ __('Save or print this page. The link works for 30 days.') }}</p>
</div>
@elseif (! $ready)
<h2>{{ __('Online booking is closed at the moment') }}</h2><p>{{ __('Please contact us, and we will book your shipment for you.') }}</p><a class="btn btn-primary" href="{{ $site->to('contact') }}">{{ __('Contact us') }}</a>
@else
@if (! $customer && $site->shows('customer-login'))<p class="mb-4">{{ __('You can book without an account.') }} <a href="{{ $site->to('customer-login') }}">{{ __('Sign in or open one') }}</a> {{ __('to keep your addresses and shipments together.') }}</p>@endif
<div id="booking" data-props="{{ json_encode($props) }}"></div>
<noscript><div class="notice warn"><p>{{ __('Booking online needs JavaScript. You can also call us or visit a branch.') }}</p></div></noscript>
@push('scripts')<x-script-texts />@vite('resources/js/booking.js')@endpush
@endisset
