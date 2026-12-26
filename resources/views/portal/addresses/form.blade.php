@php $title = $address->exists ? $address->title() : __('Add an address'); $places = $list === 'places'; @endphp
<x-dynamic-component :component="$layout" :title="$title">
    <x-page-head :title="$title" :back="$back" :back-label="__('Addresses')" />
    <section class="panel" style="max-width:760px"><x-form :action="$action" :method="$address->exists ? 'put' : 'post'"><div class="panel-body">
        <x-field name="label" label="Short name" :value="$address->label" optional :hint="$places ? 'Such as Main store or Warehouse 2.' : 'Such as Head office.'" />
        @if ($places && count($kinds) > 1)<x-field name="kind" label="Type" :options="$kinds" :value="$address->kind" />@elseif ($places)<input type="hidden" name="kind" value="{{ array_key_first($kinds) }}">@endif
        <div class="row g-3"><div class="col-sm-6"><x-field name="name" label="Contact person" :value="$address->name" /></div><div class="col-sm-6"><x-field name="company" label="Company" :value="$address->company" optional /></div></div>
        <div class="row g-3"><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" :value="$address->phone" /></div><div class="col-sm-6"><x-field name="email" type="email" label="Email" :value="$address->email" optional /></div></div>
        <x-address :model="$address" :countries="$countries" />
        @if ($places)<x-switch name="is_default" label="Use this first" hint="Chosen for you when you book." :checked="$address->is_default" />@endif
    </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Save address') }}</button></div></x-form></section>
</x-dynamic-component>
