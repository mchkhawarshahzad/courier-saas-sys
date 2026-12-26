@php $rows = old('prices', $plan->exists ? $plan->prices->map(fn ($p) => ['currency' => $p->currency, 'billing_interval' => $p->billing_interval->value, 'amount' => rtrim(rtrim($p->amount, '0'), '.')])->all() : [['currency' => 'USD', 'billing_interval' => 'monthly'], ['currency' => 'USD', 'billing_interval' => 'annual']]); @endphp
<x-layouts.panel :title="$plan->exists ? $plan->name : 'New plan'">
    <x-page-head :title="$plan->exists ? $plan->name : 'New plan'" :back="route('platform.plans.index')" back-label="Plans">
        @if ($plan->exists)<form method="post" action="{{ route('platform.plans.destroy', $plan) }}" data-confirm="Delete {{ $plan->name }}?" data-confirm-text="Only plans that no company has used can be deleted." data-confirm-button="Delete">@csrf @method('delete')<button class="btn btn-bad">Delete</button></form>@endif
    </x-page-head>
    <x-form :action="$plan->exists ? route('platform.plans.update', $plan) : route('platform.plans.store')" :method="$plan->exists ? 'put' : 'post'">
        <div class="split even">
            <div class="stack">
                <section class="panel"><div class="panel-head"><h2>Basics</h2></div><div class="panel-body">
                    <x-field name="name" label="Name" :value="$plan->name" /><x-field name="description" label="Short description" :value="$plan->description" optional />
                    <div class="row gx-3"><div class="col-sm-4"><x-field name="trial_days" type="number" min="0" label="Trial days" :value="$plan->trial_days" /></div><div class="col-sm-4"><x-field name="grace_days" type="number" min="0" label="Grace days" :value="$plan->grace_days" /></div><div class="col-sm-4"><x-field name="sort_order" type="number" min="0" label="Order" :value="$plan->sort_order" /></div></div>
                    <x-switch name="is_active" label="Can be sold" :checked="$plan->is_active" hint="Off keeps it for companies already on it." /><x-switch name="is_public" label="Show on the public site" :checked="$plan->is_public" />
                </div></section>
                @if ($addons->isNotEmpty())<section class="panel"><div class="panel-head"><h2>Add-ons in this plan</h2></div><div class="panel-body"><p class="soft">Everyone on the plan has them, for as long as they are listed here. Prices per use still count.</p>@foreach ($addons as $a)<x-field :name="'bundled['.$a->id.']'" type="number" min="0" max="10000" :label="$a->name" :value="$bundled[$a->id] ?? null" optional :hint="$a->gives()" />@endforeach</div></section>@endif
                <section class="panel"><div class="panel-head"><h2>Prices</h2><button type="button" class="btn btn-sm btn-plain" data-price-add><i class="bi bi-plus-lg" aria-hidden="true"></i>Add price</button></div><div class="panel-body">
                    @error('prices')<div class="invalid-feedback mb-2">{{ $message }}</div>@enderror
                    <div class="row g-2 mb-1 soft small" aria-hidden="true"><div class="col-4">Currency</div><div class="col-4">Billed</div><div class="col">Amount</div><div class="col-auto" style="width:2.5rem"></div></div>
                    <div data-price-rows>@foreach ($rows as $i => $row)@include('platform.plans._price-row')@endforeach</div>
                    <template id="price-row">@include('platform.plans._price-row', ['i' => '__i__', 'row' => []])</template>
                </div></section>
            </div>
            <section class="panel"><div class="panel-head"><h2>Limits</h2></div><div class="panel-body">
                @foreach ($catalogue as $key => $f)
                    @php $value = $plan->exists ? $plan->featureValue($key) : 0; $later = $f['phase'] ? "Enforced from phase {$f['phase']}" : null; @endphp
                    @if ($f['type'] === 'switch')
                        <x-switch :name="'features['.$key.']'" :label="$f['label']" :checked="$value !== 0" :hint="$later" />
                    @else
                        <div class="row gx-3 align-items-start"><div class="col"><x-field :name="'features['.$key.']'" :id="'f-'.$key" type="number" min="0" :label="$f['label'].($f['unit'] ? ' ('.$f['unit'].')' : '')" :value="$value" :hint="$later" /></div>
                            <div class="col-auto" style="padding-top:2.15rem"><div class="form-check"><input class="form-check-input" type="checkbox" value="1" id="u-{{ $key }}" name="unlimited[{{ $key }}]" data-unlimited="f-{{ $key }}" @checked(old('_token') ? old("unlimited.$key") : $value === null)><label class="form-check-label" for="u-{{ $key }}">Unlimited</label></div></div></div>
                    @endif
                @endforeach
            </div><div class="panel-foot"><button class="btn btn-primary" type="submit">Save plan</button><a class="btn" href="{{ route('platform.plans.index') }}">Cancel</a></div></section>
        </div>
    </x-form>
</x-layouts.panel>
