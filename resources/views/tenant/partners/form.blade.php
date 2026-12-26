@php $picked = old('_token') ? (array) old('branches', []) : $chosen; $kind = old('kind', $p->kind); @endphp
<x-layouts.panel :title="$p->exists ? $p->name : __('Add a partner')">
    <x-page-head :title="$p->exists ? $p->name : __('Add a partner')" :back="$p->exists ? route('tenant.partners.show', $p) : route('tenant.partners.index')" :back-label="$p->exists ? $p->name : __('Partners')" />
    <x-form :action="$p->exists ? route('tenant.partners.update', $p) : route('tenant.partners.store')" :method="$p->exists ? 'put' : 'post'"><div class="split"><div class="stack">
        <section class="panel"><div class="panel-head"><h2>{{ __('Company') }}</h2></div><div class="panel-body">
            @unless ($p->exists)<x-field name="kind" label="Kind" :options="array_map(__(...), $p::KINDS)" :value="$p->kind" hint="A franchise runs branches of yours. A delivery partner carries parcels you hand over." />@endunless
            <div class="row"><div class="col-sm-4"><x-field name="code" label="Code" maxlength="12" :value="$p->code" /></div><div class="col-sm-8"><x-field name="name" label="Name" maxlength="120" :value="$p->name" /></div>
            <div class="col-sm-6"><x-field name="contact_name" label="Contact person" maxlength="120" :value="$p->contact_name" optional /></div><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" maxlength="40" :value="$p->phone" optional /></div>
            <div class="col-sm-6"><x-field name="email" type="email" label="Email" :value="$p->email" optional /></div><div class="col-sm-6"><x-field name="tax_number" label="Tax number" maxlength="60" :value="$p->tax_number" optional /></div></div>
            <x-field name="bank_details" type="textarea" label="Bank details" maxlength="500" hint="Printed on the statement, so whoever pays has them at hand." :value="$p->bank_details" optional />
            <x-switch name="is_active" label="Earns commission" :checked="$p->is_active" hint="When off, nothing new is earned. What was earned stays." /></div></section></div>
        <div class="stack">@if ($p->kind === 'franchise')
            <section class="panel"><div class="panel-head"><h2>{{ __('Franchise') }}</h2></div><div class="panel-body">
            <x-field name="owner" label="Owner" :options="$owners" :value="$p->owner?->ulid" placeholder-option="Nobody signs in for them" hint="Give this person the role Franchise owner. The branches below are assigned to them." optional />
            <fieldset><legend class="form-label">{{ __('Branches') }}</legend>@if ($branches->isEmpty())<p class="soft">{{ __('Every branch belongs to a franchise already.') }}</p>@else<div class="d-grid gap-2">@foreach ($branches as $b)<label class="choice py-2"><span class="d-flex gap-2"><input class="form-check-input" type="checkbox" name="branches[]" value="{{ $b->ulid }}" @checked(in_array($b->ulid, $picked, true))><span>{{ $b->title() }}</span></span></label>@endforeach</div>@endif
            <div class="form-text mt-2">{{ __('Only for a franchise. A branch belongs to one franchise.') }}</div></fieldset></div></section>@endif</div></div>
        <div class="mt-3"><button class="btn btn-primary">{{ __('Save') }}</button></div></x-form>
</x-layouts.panel>
