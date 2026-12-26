<x-layouts.panel :title="$page->title">
    <x-page-head :title="$page->title" :back="route('tenant.website.pages.index', ['language' => $page->locale])" :back-label="__('Pages')">@if ($page->is_starter)<x-slot:meta><p><x-tag tone="warn">{{ __('Example text') }}</x-tag> {{ __('Saving marks it as yours.') }}</p></x-slot:meta> @endif</x-page-head>
    <div id="page-builder" data-props="{{ json_encode($props) }}"></div>
    @push('scripts')@vite('resources/js/website.js')@endpush
</x-layouts.panel>
