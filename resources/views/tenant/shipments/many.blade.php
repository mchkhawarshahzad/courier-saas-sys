<x-layouts.panel :title="__('Update many')">
    <x-page-head :title="__('Update many')" :text="__('Scan or paste tracking numbers, choose one status, and apply it to all.')" />
    <div class="split even">
        <section class="panel">@if ($statuses->isEmpty())<div class="panel-body">{{ __('Your role cannot change shipment statuses.') }}</div>@else<x-form :action="route('tenant.shipments.many.update')"><div class="panel-body"><input type="hidden" name="operation_id" value="{{ $operation }}">
            <x-field name="numbers" type="textarea" label="Tracking numbers" rows="9" class="mono" hint="One per line. A scanner that ends with Enter works directly. Up to 200." autofocus />
            <x-field name="to" label="New status" :options="$statuses->pluck('label', 'code')" />
            <x-field name="branch" label="Branch" :options="$workplaces->mapWithKeys(fn ($b) => [$b->ulid => $b->title()])" :value="$workplaces->first()?->ulid" hint="Where the parcels are." optional />
            <x-field name="remarks" label="Remark" maxlength="500" optional />
        </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Update shipments') }}</button></div></x-form>@endif</section>
        <section class="panel" aria-live="polite"><div class="panel-head"><h2>{{ __('Result') }}</h2>@if ($results)<span class="soft num">{{ __(':ok of :all updated', ['ok' => count(array_filter($results, fn ($r) => $r[1])), 'all' => count($results)]) }}</span>@endif</div>
            @if ($results)<ul class="log">@foreach (collect($results)->sortBy(fn ($r) => $r[1]) as [$number, $ok, $text])<li><div><span class="mono">{{ $number }}</span><div class="small">{{ $text }}</div></div><x-tag :tone="$ok ? 'good' : 'bad'">{{ $ok ? __('Done') : __('Not changed') }}</x-tag></li>@endforeach</ul>
            @else<div class="panel-body soft">{{ __('Each number is reported here. Numbers that could not be updated stay in the box.') }}</div>@endif</section>
    </div>
</x-layouts.panel>
