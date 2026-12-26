@php $title = $merchant->exists ? __('Edit :name', ['name' => $merchant->business_name]) : __('Add a merchant'); $back = $merchant->exists ? route('tenant.merchants.show', $merchant) : route('tenant.merchants.index'); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="$back" :back-label="$merchant->exists ? $merchant->business_name : __('Merchants')" />
    @if (! $merchant->exists && ! auth()->user()->hasPermission('merchants.approve'))<div class="notice mb-3"><i class="bi bi-info-circle" aria-hidden="true"></i><p>{{ __('A colleague who may decide on merchants approves the account before it can book.') }}</p></div>@endif
    <x-form :action="$merchant->exists ? route('tenant.merchants.update', $merchant) : route('tenant.merchants.store')" :method="$merchant->exists ? 'put' : 'post'"><div class="split even">
        <section class="panel"><div class="panel-head"><h2>{{ __('Business') }}</h2></div><div class="panel-body">
            <x-field name="business_name" label="Business name" :value="$merchant->business_name" /><x-field name="contact_name" label="Contact person" :value="$merchant->contact_name" />
            <div class="row g-3"><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" :value="$merchant->phone" /></div><div class="col-sm-6"><x-field name="email" type="email" label="Email" :value="$merchant->email" optional /></div></div>
            <x-field name="tax_number" label="Tax number" :value="$merchant->tax_number" optional />
            <x-field name="billing_type" label="Payment" :options="array_map(__(...), \App\Modules\Merchants\Models\Merchant::BILLING)" :value="$merchant->billing_type" hint="Only merchants billed to account can use “Merchant account” at booking." />
            <x-field name="branch" label="Home branch" :options="$branches" :value="$merchant->branch?->ulid" :placeholder-option="$everywhere ? 'All branches' : 'Choose a branch'" :optional="$everywhere" hint="Staff of other branches do not see merchants with a home branch." />
        </div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Pickup address') }}</h2></div><div class="panel-body"><x-address :model="$merchant" :countries="$countries" /><x-field name="notes" type="textarea" label="Internal notes" :value="$merchant->notes" optional /></div>
            <div class="panel-foot"><button class="btn btn-primary" type="submit">{{ $merchant->exists ? __('Save merchant') : __('Add merchant') }}</button><a class="btn" href="{{ $back }}">{{ __('Cancel') }}</a></div></section>
    </div></x-form>
</x-layouts.panel>
