<x-layouts.panel :title="__('Number formats')">
    <x-page-head :title="__('Services and rates')" />
    @include('tenant.operations._tabs', ['tab' => 'numbers'])
    <section class="panel" style="max-width:760px"><x-form :action="route('tenant.operations.numbers.update')" method="put"><fieldset @cannot('operations.manage') disabled @endcannot><div class="panel-body">
        <x-field name="tracking_pattern" label="Tracking number" :value="$settings->tracking_pattern" class="mono" :hint="__('Now: :example', ['example' => $examples['tracking_pattern']])" />
        <x-field name="awb_pattern" label="Airway bill number" :value="$settings->awb_pattern" class="mono" :hint="__('Now: :example', ['example' => $examples['awb_pattern']])" />
        <dl class="facts"><dt class="mono">{SEQ:7}</dt><dd>{{ __('Counter with 7 digits (4 to 12). Required. It never restarts.') }}</dd><dt class="mono">{CHECK}</dt><dd>{{ __('Check digit that catches typing errors') }}</dd><dt class="mono">{YY} {MM}</dt><dd>{{ __('Year and month of booking') }}</dd><dt class="mono">{BRANCH}</dt><dd>{{ __('Code of the origin branch') }}</dd></dl>
    </div>@can('operations.manage')<div class="panel-foot"><button class="btn btn-primary">{{ __('Save formats') }}</button></div>@endcan</fieldset></x-form></section>
</x-layouts.panel>
