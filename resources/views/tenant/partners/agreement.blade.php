@php $rows = old('rules', $last ? $last->rules->map(fn ($r) => ['event' => $r->event, 'service' => $r->service?->ulid, 'type' => $r->type, 'value' => rtrim(rtrim($r->value, '0'), '.')])->all() : [['event' => $p->kind === 'franchise' ? 'booking' : 'delivery']]); @endphp
<x-layouts.panel :title="__('New agreement')">
    <x-page-head :title="__('New agreement')" :text="__('Commissions are earned from the first day to the last. Rules are never changed later: end the agreement and add another.')" :back="route('tenant.partners.show', $p)" :back-label="$p->name" />
    <x-form :action="route('tenant.partners.agreements.store', $p)" files>
        <section class="panel mb-3"><div class="panel-body"><div class="row"><div class="col-sm-4"><x-field name="number" label="Number" maxlength="60" /></div><div class="col-sm-4"><x-field name="starts_on" type="date" label="First day" :value="$today" /></div><div class="col-sm-4"><x-field name="ends_on" type="date" label="Last day" optional /></div>
            <div class="col-sm-6"><x-field name="note" label="Note" maxlength="500" optional /></div><div class="col-sm-6"><x-field name="file" type="file" label="Signed agreement" hint="PDF or image, up to 5 MB." accept=".pdf,.jpg,.jpeg,.png,.webp" optional /></div></div></div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Commissions') }}</h2><button type="button" class="btn btn-sm btn-plain" data-row-add="rules"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Add a commission') }}</button></div><div class="panel-body">
            @error('rules')<div class="notice bad mb-3"><p>{{ $message }}</p></div>@enderror
            <div data-rows="rules">@foreach ($rows as $i => $row)@include('tenant.partners._rule')@endforeach</div><template id="rules-row">@include('tenant.partners._rule', ['i' => '__i__', 'row' => []])</template>
            <p class="soft small mb-0">{{ __('A rule for one service comes before the rule for all. Percentages are counted without tax: booking and delivery on the freight, the share of revenue on every charge. Fixed amounts are in :currency.', ['currency' => $currency]) }}</p></div></section>
        <div class="mt-3"><button class="btn btn-primary">{{ __('Save agreement') }}</button></div></x-form>
</x-layouts.panel>
