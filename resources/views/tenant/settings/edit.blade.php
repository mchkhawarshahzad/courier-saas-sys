<x-layouts.panel :title="__('Settings')">
    <x-page-head :title="__('Settings')" />
    <nav class="tabs" aria-label="{{ __('Settings sections') }}">@foreach (['profile' => 'Company profile', 'regional' => 'Regional', 'branding' => 'Branding'] as $key => $label)<a href="{{ route('tenant.settings', $key) }}" @if ($section === $key) aria-current="page" @endif>{{ __($label) }}</a>@endforeach</nav>
    <section class="panel" style="max-width:760px"><x-form :action="route('tenant.settings.update', $section)" method="put" :files="$section === 'branding'">
        <fieldset @cannot('settings.update') disabled @endcannot><div class="panel-body">@include('tenant.settings._'.$section)</div>
            @can('settings.update')<div class="panel-foot"><button class="btn btn-primary" type="submit">{{ __('Save settings') }}</button></div>@endcan</fieldset></x-form></section>
</x-layouts.panel>
