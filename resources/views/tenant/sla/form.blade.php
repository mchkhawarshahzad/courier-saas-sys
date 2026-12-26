@php $P = \App\Modules\Sla\Models\SlaPolicy::class; $title = $p->exists ? $p->name : __('Add a rule'); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.sla.policies')" :back-label="__('Rules for promises')" />
    <x-form :action="$p->exists ? route('tenant.sla.update', $p) : route('tenant.sla.store')" :method="$p->exists ? 'put' : 'post'"><div class="split">
        <section class="panel"><div class="panel-body">
            <x-field name="name" label="Name" maxlength="80" :value="$p->name" />
            <div class="row g-3"><div class="col-sm-6"><x-field name="kind" label="What is promised" :options="array_map(__(...), $P::KINDS)" :value="$p->kind" /></div><div class="col-sm-6"><x-field name="hours" type="number" min="1" max="2000" label="Within" append="hours" hint="72 hours are three days." :value="$p->hours" /></div></div>
            <x-field name="starts" label="The clock starts at" :options="array_map(__(...), $P::STARTS)" :value="$p->starts" />
            <x-switch name="skip_holds" label="Stop the clock while a parcel is on hold" :checked="$p->skip_holds" />
            <x-switch name="skip_closed_days" label="Leave out closed days" hint="The days set under Tickets, Rules. Without them every day counts." :checked="$p->skip_closed_days" />
            <x-switch name="is_active" label="In use" hint="Parcels booked before keep their promise." :checked="$p->is_active" />
        </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Save') }}</button></div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('For which parcels') }}</h2></div><div class="panel-body">
            <x-field name="service" label="Service" :options="$services" :value="$p->service?->ulid" placeholder-option="Every service" optional /><x-field name="merchant" label="Merchant" :options="$merchants" :value="$p->merchant?->ulid" placeholder-option="Every merchant" optional />
            <x-field name="from_country" label="From" :options="$countries" :value="$p->from_country" placeholder-option="Every country" optional /><x-field name="to_country" label="To" :options="$countries" :value="$p->to_country" placeholder-option="Every country" optional />
        </div></section>
    </div></x-form>
</x-layouts.panel>
