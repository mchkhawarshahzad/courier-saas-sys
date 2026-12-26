@php $v = fn ($k) => $input[$k] ?? null; @endphp
<div class="w-form even">
    <form method="get" action="{{ $site->to('rates') }}#prices" novalidate>
        @foreach (['from' => 'From', 'to' => 'To'] as $p => $l)<div class="row g-3"><div class="col-sm-6">@include('site.tools._input', ['name' => "{$p}_country", 'label' => $p === 'from' ? 'From country' : 'To country', 'options' => $countries])</div><div class="col-sm-6">@include('site.tools._input', ['name' => "{$p}_city", 'label' => $p === 'from' ? 'From city' : 'To city', 'optional' => true])</div></div>@endforeach
        <div class="row g-3"><div class="col-6 col-sm-3">@include('site.tools._input', ['name' => 'weight', 'label' => 'Weight, kg'])</div>@foreach (['length' => 'Length, cm', 'width' => 'Width, cm', 'height' => 'Height, cm'] as $k => $l)<div class="col-6 col-sm-3">@include('site.tools._input', ['name' => $k, 'label' => $l, 'bare' => true])</div>@endforeach</div>
        <p class="soft">{{ __('Size matters for large, light parcels. You can leave it out.') }}</p>
        <button class="btn btn-primary">{{ __('See prices') }}</button>
    </form>
    <div id="prices" aria-live="polite">
        @if (! $asked || $problems->isNotEmpty())<p class="soft m-0">{{ __('Enter the weight, and the prices of all our services appear here.') }}</p>
        @elseif ($offers === [])<h2>{{ __('No online price for this parcel') }}</h2><p>{{ __('We have no fixed price for this route or weight. Ask us, and we will give you one.') }}</p><a class="btn btn-plain" href="{{ $site->to('contact') }}">{{ __('Ask for a price') }}</a>
        @else<h2>{{ __('Prices') }}</h2><ul class="w-offers">@foreach ($offers as [$service, $quote])<li><div><h3>{{ __($service->name) }}</h3><span class="soft">{{ __('Delivery in :time', ['time' => \App\Modules\Shipments\Http\BookingForm::duration($service)]) }}</span></div><span class="price num">{{ $quote->total->format() }}</span>@if ($canBook)<a class="btn btn-primary" href="{{ $site->to('book', [...array_filter($input), 'service' => $service->ulid]) }}">{{ __('Book') }}</a>@endif
            <details><summary>{{ __('What is in the price') }}</summary><p class="soft num mt-2 mb-1">{{ __('Charged for :n kg', ['n' => rtrim(rtrim($quote->chargeableWeight, '0'), '.')]) }}</p><table class="sums num"><tbody>@foreach ($quote->charges as $charge)<tr><th scope="row">{{ \App\Modules\Pricing\Quoter::describe($charge['description']) }}</th><td>{{ $charge['amount']->format() }}</td></tr>@endforeach</tbody></table></details></li>@endforeach</ul>@endif
    </div>
</div>
