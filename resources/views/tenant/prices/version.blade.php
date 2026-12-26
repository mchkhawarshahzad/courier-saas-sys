@php $title = $version->card->name.' · '.__('Version :n', ['n' => $version->version]); $draft = $version->status === 'draft'; @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.prices.show', $version->card)" :back-label="$version->card->name" :text="$draft ? __('A draft. Bookings keep using the published prices until you publish it.') : __($version::STATES[$version->state()]).' · '.($version->effective_from?->isoFormat('LL') ?? __('From the start')).' – '.($version->effective_to?->isoFormat('LL') ?? __('open'))">
        <a class="btn btn-plain" href="{{ route('tenant.prices.try', $version) }}">{{ __('Try on recent shipments') }}</a>
        @if ($draft)@can('pricing.publish')<button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#publish">{{ __('Publish') }}</button>@endcan @endif</x-page-head>
    @if ($editor)<div id="prices" data-props="{{ json_encode($editor) }}"><p class="soft">{{ __('Loading the form…') }}</p><noscript>{{ __('Editing prices needs JavaScript.') }}</noscript></div>@push('scripts')@vite('resources/js/booking.js')@endpush
        @if ($version->version > 1)<form class="mt-4" method="post" action="{{ route('tenant.prices.version.discard', $version) }}" data-confirm="{{ __('Delete this draft?') }}">@csrf @method('delete')<button class="btn btn-bad">{{ __('Delete draft') }}</button></form>@endif
    @else<div class="stack" style="max-width:900px">@include('tenant.prices._prices')</div>@endif
    @if ($draft)@can('pricing.publish')<x-modal id="publish" :title="__('Publish these prices')"><x-form :action="route('tenant.prices.version.publish', $version)" scope="publish">
        <p>{{ __('The saved draft applies to bookings from this day on. Shipments already booked keep their price. A published version can no longer be changed.') }}</p>
        <x-field name="from" type="date" label="Valid from" :value="$today" :min="$today" /><button class="btn btn-primary">{{ __('Publish prices') }}</button></x-form></x-modal>@endcan @endif
</x-layouts.panel>
