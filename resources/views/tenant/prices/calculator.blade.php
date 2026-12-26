<x-layouts.panel :title="__('Calculator')">
    <x-page-head :title="__('Prices')" />
    @include('tenant.prices._tabs', ['tab' => 'calculator'])
    <div class="split">
        <section class="panel"><form method="get" action="{{ route('tenant.prices.calculator') }}" novalidate><div class="panel-body"><div class="row g-3">
            @php $q = fn ($k, $d = null) => old($k, request()->query($k, $d)); $countries = \App\Core\Support\Regions::countries(); @endphp
            <div class="col-sm-6"><x-field name="service" label="Service" :options="$services->pluck('name', 'ulid')" :value="$q('service')" /></div>
            <div class="col-sm-6"><x-field name="merchant" label="Merchant" :options="$merchants->pluck('business_name', 'ulid')" :value="$q('merchant')" placeholder-option="No merchant" optional /></div>
            <div class="col-sm-6"><x-field name="from_country" label="From country" :options="$countries" :value="$q('from_country', $country)" /></div><div class="col-sm-6"><x-field name="from_city" label="From city" :value="$q('from_city')" optional /></div>
            <div class="col-sm-6"><x-field name="to_country" label="To country" :options="$countries" :value="$q('to_country', $country)" /></div><div class="col-sm-6"><x-field name="to_city" label="To city" :value="$q('to_city')" optional /></div>
            <div class="col-sm-4"><x-field name="weight" label="Weight" append="kg" inputmode="decimal" :value="$q('weight')" /></div><div class="col-sm-4"><x-field name="km" label="Distance" append="km" inputmode="decimal" :value="$q('km')" optional /></div><div class="col-sm-4"><x-field name="currency" label="Currency" :options="array_combine($currencies, $currencies)" :value="$q('currency')" /></div>
            <div class="col-sm-4"><x-field name="cod" label="Cash on delivery" inputmode="decimal" :value="$q('cod')" optional /></div><div class="col-sm-4"><x-field name="value" label="Insured value" inputmode="decimal" :value="$q('value')" optional /></div><div class="col-sm-4"><x-field name="code" label="Promotion code" :value="$q('code')" optional /></div>
        </div></div><div class="panel-foot"><button class="btn btn-primary">{{ __('Calculate') }}</button></div></form></section>
        <section class="panel price-box" aria-live="polite"><div class="panel-body">@if ($quote)<p class="soft num">{{ __('Charged for :n kg', ['n' => \App\Modules\Pricing\Quoter::plain($quote->chargeableWeight)]) }}</p>
            <table class="sums num"><tbody>@foreach ($quote->charges as $c)<tr><th scope="row">{{ \App\Modules\Pricing\Quoter::describe($c['description']) }}</th><td>{{ $c['amount']->format() }}</td></tr>@endforeach<tr class="total"><th scope="row">{{ __('Total') }}</th><td>{{ $quote->total->format() }}</td></tr></tbody></table>
            @if ($list)<p class="soft mt-3 mb-0">{{ __('From') }} <a href="{{ route('tenant.prices.version', $list) }}">{{ $list->card->name }}, {{ __('version :n', ['n' => $list->version]) }}</a>@if ($rule), {{ $rule->place('from') }} → {{ $rule->place('to') }}@endif</p>@endif
            @elseif ($problem)<p class="m-0">{{ $problem }}</p>@else<p class="soft m-0">{{ __('Fill in the parcel to see the price and the list it comes from.') }}</p>@endif</div></section>
    </div>
</x-layouts.panel>
