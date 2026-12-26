@php $user = auth('web')->user(); $active = $user->merchant->status === \App\Modules\Merchants\Enums\MerchantStatus::Active; $open = $requests->whereIn('status', ['open', 'accepted'])->pluck('kind')->all(); $cat = $s->category->value; @endphp
<x-layouts.panel :title="$s->tracking_no">
    <x-page-head :title="$s->tracking_no" :back="route('tenant.portal.shipments.index')" :back-label="__('Shipments')">
        <x-slot:meta><p class="d-flex flex-wrap gap-2 align-items-center"><x-status :shipment="$s" :statuses="$statuses" />@if ($s->isDelayed())<x-tag tone="bad">{{ __('Late') }}</x-tag>@endif</p></x-slot:meta>
        <a class="btn btn-plain" target="_blank" href="{{ route('tenant.portal.shipments.print', ['document' => 'labels', 's' => [$s->ulid]]) }}"><i class="bi bi-upc" aria-hidden="true"></i>{{ __('Label') }}</a>
        <a class="btn btn-plain" target="_blank" href="{{ route('tenant.portal.shipments.print', ['document' => 'airway-bills', 's' => [$s->ulid]]) }}">{{ __('Airway bill') }}</a>
        @if ($active)@can('portal.book')<a class="btn btn-plain" href="{{ route('tenant.portal.book', ['again' => $s->ulid]) }}">{{ __('Book again') }}</a>@endcan
        @can('portal.support')<a class="btn btn-plain" href="{{ route('tenant.portal.support.create', ['shipment' => $s->ulid]) }}">{{ __('Report a problem') }}</a>@endcan
        @can('portal.requests')@if (! $s->isClosed())
            @if ($cat === 'booked' && ! in_array('pickup', $open, true))<a class="btn btn-plain" href="{{ route('tenant.portal.requests.create', ['pickup', 's' => $s->ulid]) }}">{{ __('Request a pickup') }}</a>@endif
            @if (in_array($cat, ['booked', 'pickup', 'facility'], true) && ! in_array('cancellation', $open, true))<a class="btn btn-plain" href="{{ route('tenant.portal.requests.create', ['cancellation', 's' => $s->ulid]) }}">{{ __('Ask to cancel') }}</a>
            @elseif (! in_array($cat, ['booked', 'returning'], true) && ! in_array('return', $open, true))<a class="btn btn-plain" href="{{ route('tenant.portal.requests.create', ['return', 's' => $s->ulid]) }}">{{ __('Ask for a return') }}</a>@endif
        @endif @endcan @endif
    </x-page-head>
    @foreach ($requests as $r)<div class="notice {{ $r->status === 'declined' ? 'warn' : '' }} mb-3"><i class="bi bi-arrow-left-right" aria-hidden="true"></i><p><strong>{{ __($r::KINDS[$r->kind][0]) }}</strong>: {{ __($r::STATES[$r->status][0]) }}@if ($r->reply). {{ $r->reply }}@endif</p></div>@endforeach
    @include('portal.shipments._details', ['proofs' => $s->proofs])
</x-layouts.panel>
