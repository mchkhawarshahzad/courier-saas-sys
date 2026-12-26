@php $site = app(\App\Modules\Website\Site::class); @endphp
<x-layouts.account :title="$s->tracking_no">
    <x-page-head :title="$s->tracking_no" :back="route('tenant.account.dashboard')" :back-label="__('My shipments')"><x-slot:meta><p><x-status :shipment="$s" :statuses="$statuses" /></p></x-slot:meta>
        <a class="btn btn-plain" target="_blank" href="{{ route('tenant.account.shipments.print', ['document' => 'labels', 's' => [$s->ulid]]) }}">{{ __('Label') }}</a>@if ($site->shows('book'))<a class="btn btn-plain" href="{{ $site->to('book', ['again' => $s->ulid]) }}">{{ __('Book again') }}</a>@endif <a class="btn btn-plain" href="{{ route('tenant.account.support.create', ['shipment' => $s->ulid]) }}">{{ __('Report a problem') }}</a></x-page-head>
    @include('portal.shipments._details')
</x-layouts.account>
