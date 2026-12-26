<x-field name="name" label="Company name" :value="$tenant->name" autocomplete="organization" />
<div class="row gx-3"><div class="col-sm-6"><x-field name="email" type="email" label="Contact email" :value="$tenant->email" /></div><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" :value="$tenant->phone" /></div></div>
<x-field name="address" label="Street address" :value="$tenant->address" autocomplete="street-address" />
<div class="row gx-3"><div class="col-sm-6"><x-field name="city" label="City" :value="$tenant->city" /></div><div class="col-sm-6"><x-field name="country" label="Country" :options="$countries" :value="$tenant->country" /></div></div>
