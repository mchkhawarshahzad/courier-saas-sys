<x-layouts.panel :title="__('Online booking')">
    <x-page-head :title="__('Services')" />
    @include('tenant.operations._tabs', ['tab' => 'online'])
    <section class="panel" style="max-width:760px"><x-form :action="route('tenant.operations.online.update')" method="put"><fieldset @cannot('operations.manage') disabled @endcannot><div class="panel-body">
        <x-field name="online_branch" label="Branch for other pickup cities" :options="$branches->mapWithKeys(fn ($b) => [$b->ulid => $b->title()])" :value="$online" placeholder-option="None, refuse the booking" hint="Bookings from the website and the merchant portal go to the branch that collects in the sender’s city. This branch takes the rest." optional />
    </div>@can('operations.manage')<div class="panel-foot"><button class="btn btn-primary">{{ __('Save') }}</button></div>@endcan</fieldset></x-form></section>
</x-layouts.panel>
