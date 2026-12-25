@php $s = $shipment; @endphp
<x-layouts.panel :title="__('Edit :name', ['name' => $s->tracking_no])">
    <x-page-head :title="__('Edit :name', ['name' => $s->tracking_no])" :text="__('Weights, prices and countries stay as booked. To change those, cancel the shipment and book it again.')" :back="route('tenant.shipments.show', $s)" :back-label="$s->tracking_no" />
    <x-form :action="route('tenant.shipments.update', $s)" method="put"><div class="stack">
        <div class="split even">@foreach (['receiver' => 'Receiver', 'sender' => 'Sender'] as $p => $l)<section class="panel"><div class="panel-head"><h2>{{ __($l) }}</h2></div><div class="panel-body">
            <x-field :name="$p.'_name'" label="Name" :value="$s->{$p.'_name'}" /><x-field :name="$p.'_company'" label="Company" :value="$s->{$p.'_company'}" optional />
            <div class="row g-3"><div class="col-sm-6"><x-field :name="$p.'_phone'" type="tel" label="Phone" :value="$s->{$p.'_phone'}" /></div><div class="col-sm-6"><x-field :name="$p.'_email'" type="email" label="Email" :value="$s->{$p.'_email'}" optional /></div></div>
            <x-field :name="$p.'_line1'" label="Address" :value="$s->{$p.'_line1'}" /><x-field :name="$p.'_line2'" label="Address line 2" :value="$s->{$p.'_line2'}" optional />
            <div class="row g-3"><div class="col-sm-4"><x-field :name="$p.'_city'" label="City" :value="$s->{$p.'_city'}" /></div><div class="col-sm-4"><x-field :name="$p.'_state'" label="State" :value="$s->{$p.'_state'}" optional /></div><div class="col-sm-4"><x-field :name="$p.'_postal_code'" label="Postcode" :value="$s->{$p.'_postal_code'}" optional /></div></div>
            <p class="soft m-0">{{ $countries[$s->{$p.'_country'}] ?? $s->{$p.'_country'} }}</p></div></section>@endforeach</div>
        <section class="panel"><div class="panel-head"><h2>{{ __('Delivery') }}</h2></div><div class="panel-body">
            <div class="row g-3"><div class="col-md-6"><x-field name="destination_branch" label="Destination branch" :options="$branches" :value="$s->destination?->ulid" placeholder-option="Not decided" optional /></div><div class="col-md-6"><x-field name="expected_delivery_at" type="datetime-local" label="Expected delivery" :value="$s->expected_delivery_at?->setTimezone(\App\Core\Support\LocalTime::timezone())->format('Y-m-d\TH:i')" optional /></div></div>
            <div class="row g-3"><div class="col-md-4"><x-field name="pickup_date" type="date" label="Pickup date" :value="$s->pickup_date?->format('Y-m-d')" optional /></div><div class="col-md-4"><x-field name="pickup_window" label="Pickup time" :options="array_combine(\App\Modules\Shipments\Models\Shipment::PICKUP_WINDOWS, \App\Modules\Shipments\Models\Shipment::PICKUP_WINDOWS)" :value="$s->pickup_window" placeholder-option="Any time" optional /></div><div class="col-md-4"><x-field name="order_ref" label="Order reference" :value="$s->order_ref" optional /></div></div>
            <x-field name="instructions" type="textarea" label="Instructions" :value="$s->instructions" optional />
        </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Save shipment') }}</button><a class="btn" href="{{ route('tenant.shipments.show', $s) }}">{{ __('Cancel') }}</a></div></section>
    </div></x-form>
</x-layouts.panel>
