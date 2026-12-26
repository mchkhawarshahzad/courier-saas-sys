@php use App\Modules\Merchants\Models\MerchantDocument as D; @endphp
<x-layouts.panel :title="__('Company profile')">
    <x-page-head :title="$merchant->business_name"><x-slot:meta><p><span class="mono">{{ $merchant->code }}</span> <x-tag :tone="$merchant->status->tone()">{{ __($merchant->status->label()) }}</x-tag></p></x-slot:meta></x-page-head>
    <div class="split even">
        <section class="panel"><div class="panel-head"><h2>{{ __('Details') }}</h2></div><x-form :action="route('tenant.portal.business.update')" method="put" scope="business"><div class="panel-body">
            @if ($locked)<dl class="facts mb-3"><dt>{{ __('Business name') }}</dt><dd>{{ $merchant->business_name }}</dd><dt>{{ __('Tax number') }}</dt><dd>{{ $merchant->tax_number ?? '–' }}</dd><dt>{{ __('Payment') }}</dt><dd>{{ __(\App\Modules\Merchants\Models\Merchant::BILLING[$merchant->billing_type]) }}</dd></dl><p class="soft">{{ __('These were checked when your account was opened. Contact us to change them.') }}</p>
            @else<x-field name="business_name" label="Business name" :value="$merchant->business_name" /><x-field name="tax_number" label="Tax or registration number" :value="$merchant->tax_number" optional />@endif
            <x-field name="contact_name" label="Contact person" :value="$merchant->contact_name" />
            <div class="row g-3"><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" :value="$merchant->phone" /></div><div class="col-sm-6"><x-field name="email" type="email" label="Email" :value="$merchant->email" optional /></div></div>
            <x-field name="website" type="url" label="Website" :value="$merchant->website" optional />
            <x-address :model="$merchant" :countries="$countries" />
        </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Save details') }}</button></div></x-form></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Documents') }}</h2></div>
            @if ($missing)<div class="panel-body pb-0"><div class="notice warn"><i class="bi bi-file-earmark" aria-hidden="true"></i><p>{{ __('Still needed') }}: {{ implode(', ', $missing) }}</p></div></div>@endif
            @if ($documents->isNotEmpty())<ul class="log">@foreach ($documents as $d)<li><div><a href="{{ route('tenant.portal.documents.show', $d) }}">{{ __(D::TYPES[$d->type]) }}</a><div class="soft small">{{ $d->file->original_name }}</div>@if ($d->note)<div>{{ $d->note }}</div>@endif</div><div class="d-flex align-items-center gap-2"><x-tag :tone="D::STATES[$d->status][1]">{{ __(D::STATES[$d->status][0]) }}</x-tag>@if ($d->status !== 'accepted')<form method="post" action="{{ route('tenant.portal.documents.destroy', $d) }}" data-confirm="{{ __('Remove this document?') }}" data-confirm-text="{{ $d->file->original_name }}" data-confirm-button="{{ __('Remove') }}">@csrf @method('delete')<button class="btn btn-icon" aria-label="{{ __('Remove :what', ['what' => $d->file->original_name]) }}"><i class="bi bi-trash" aria-hidden="true"></i></button></form>@endif</div></li>@endforeach</ul>@endif
            <x-form :action="route('tenant.portal.documents.store')" files scope="document"><div class="panel-body"><x-field name="type" label="Document" :options="array_map(__(...), D::TYPES)" :value="array_key_first($missing)" /><x-field name="file" type="file" label="File" hint="PDF or image, up to 5 MB." accept=".pdf,.jpg,.jpeg,.png,.webp" /></div><div class="panel-foot"><button class="btn btn-plain">{{ __('Send document') }}</button></div></x-form></section>
    </div>
</x-layouts.panel>
