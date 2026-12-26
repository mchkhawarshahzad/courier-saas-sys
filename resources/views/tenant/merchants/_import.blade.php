@if ($problems = session('problems'))<div class="notice bad mb-3" role="alert"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><div><p class="mb-1"><strong>{{ __('Nothing was added. Correct these rows and upload the file again:') }}</strong></p><ul class="mb-0">@foreach ($problems as $p)<li>{{ $p }}</li>@endforeach</ul></div></div>@endif
<div class="split even">
    @foreach (['merchants' => __('Merchants'), 'customers' => __('Customers')] as $kind => $label)
        <section class="panel"><div class="panel-head"><h2>{{ $label }}</h2><a class="btn btn-sm btn-plain" href="{{ route('tenant.contacts.template', $kind) }}"><i class="bi bi-download" aria-hidden="true"></i>{{ __('Empty file') }}</a></div><div class="panel-body">
            <x-form :action="route('tenant.contacts.store')" files :scope="$kind"><input type="hidden" name="kind" value="{{ $kind }}">
                <x-field name="file" type="file" label="CSV or Excel file" accept=".csv,.txt,.xlsx" hint="Up to 2,000 rows. Whoever is here already is left out." /><button class="btn btn-primary">{{ __('Import') }}</button></x-form>
            <details class="mt-3"><summary>{{ __('Columns') }}</summary><dl class="facts mt-2">@foreach (\App\Modules\Onboarding\ContactImport::COLUMNS[$kind] as $name => [$needed, $hint])<dt class="mono">{{ $name }}</dt><dd>{{ $needed ? __('Required') : __('Optional') }}@if ($hint)<div class="soft small">{{ __($hint) }}</div>@endif</dd>@endforeach</dl></details></div></section>
    @endforeach
</div>
