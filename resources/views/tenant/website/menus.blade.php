<x-layouts.panel :title="__('Menus')">
    <x-page-head :title="__('Website')" /> @include('tenant.website._tabs') @include('tenant.website._languages', ['route' => 'tenant.website.menus'])
    @if (! $own && ! $site->isMain($locale))<div class="notice mb-3"><i class="bi bi-info-circle" aria-hidden="true"></i><p>{{ __('This language has no menus of its own yet and shows those of the main language.') }}</p></div>@endif
    <div id="menu-editor" data-props="{{ json_encode($props) }}"></div>
    @push('scripts')@vite('resources/js/website.js')@endpush
</x-layouts.panel>
