@php $plain = fn ($v) => rtrim(rtrim($v, '0'), '.'); @endphp
<x-layouts.panel :title="__('Charges')">
    <x-page-head :title="__('Services and rates')" />
    @include('tenant.operations._tabs', ['tab' => 'charges'])
    <section class="panel" style="max-width:760px"><x-form :action="route('tenant.operations.charges.update')" method="put"><fieldset @cannot('operations.manage') disabled @endcannot><div class="panel-body">
        <p class="soft measure">{{ __('Added to the freight price of every new shipment. Set a percentage to 0 to leave it out.') }}</p>
        <x-field name="weight_step" label="Round weight up to" :options="['0.100' => '0.1 kg', '0.250' => '0.25 kg', '0.500' => '0.5 kg', '1.000' => '1 kg']" :value="$settings->weight_step" />
        <div class="row g-3"><div class="col-sm-6"><x-field name="fuel_percent" label="Fuel surcharge" :value="$plain($settings->fuel_percent)" append="%" inputmode="decimal" hint="Of the freight price" /></div><div class="col-sm-6"><x-field name="insurance_percent" label="Insurance" :value="$plain($settings->insurance_percent)" append="%" inputmode="decimal" hint="Of the declared value, when insurance is chosen" /></div></div>
        <div class="row g-3"><div class="col-sm-6"><x-field name="cod_fee_percent" label="Cash on delivery fee" :value="$plain($settings->cod_fee_percent)" append="%" inputmode="decimal" hint="Of the amount collected" /></div><div class="col-sm-6"><x-field name="cod_fee_minimum" label="Lowest cash on delivery fee" :value="$plain($settings->cod_fee_minimum)" :prepend="$currency" inputmode="decimal" /></div></div>
        <div class="row g-3"><div class="col-sm-6"><x-field name="tax_name" label="Name of the tax" :value="$settings->tax_name" hint="Such as VAT or GST" /></div><div class="col-sm-6"><x-field name="tax_percent" label="Tax" :value="$plain($settings->tax_percent)" append="%" inputmode="decimal" hint="Of all charges after the discount" /></div></div>
        <h2 class="h3 mt-2">{{ __('Online booking') }}</h2>
        <x-field name="online_branch" label="Branch for other pickup cities" :options="$branches->mapWithKeys(fn ($b) => [$b->ulid => $b->title()])" :value="$online" placeholder-option="None, refuse the booking" hint="Bookings from the website and the merchant portal go to the branch that collects in the sender’s city. This branch takes the rest." optional />
    </div>@can('operations.manage')<div class="panel-foot"><button class="btn btn-primary">{{ __('Save charges') }}</button></div>@endcan</fieldset></x-form></section>
</x-layouts.panel>
