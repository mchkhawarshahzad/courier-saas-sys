{{-- Address fields shared by branches and merchants. --}}
@props(['model', 'countries'])
<x-field name="line1" label="Address" :value="$model->line1" />
<x-field name="line2" label="Address line 2" :value="$model->line2" optional />
<div class="row g-3"><div class="col-sm-6"><x-field name="city" label="City" :value="$model->city" /></div><div class="col-sm-6"><x-field name="state" label="State or region" :value="$model->state" optional /></div></div>
<div class="row g-3"><div class="col-sm-6"><x-field name="postal_code" label="Postcode" :value="$model->postal_code" optional /></div><div class="col-sm-6"><x-field name="country" label="Country" :options="$countries" :value="$model->country" /></div></div>
