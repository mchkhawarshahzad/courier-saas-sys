@php
    $picture = $site->image($c['image'] ?? null); $map = $picture ? null : \App\Modules\Website\NetworkMap::draw($lists->branches());
    $countries = \App\Modules\Website\Http\QuoteController::countries($site->tenant()->country); $rates = $site->shows('rates'); $book = $site->shows('book');
    $tabs = array_filter(['track' => ['Track', 'search'], 'price' => $rates ? ['Price', 'calculator'] : null, 'send' => $book ? ['Book', 'box-seam'] : null]);
@endphp
<section @class(['w-hero', 'pictured' => $picture])>
    @if ($picture)<img src="{{ $picture }}" alt="" fetchpriority="high">@elseif ($map)<x-network-map :map="$map" />@endif
    <div class="wrap"><h1>{{ $site->fill($c['heading']) }}</h1>@if (! empty($c['text']))<p>{{ $site->fill($c['text']) }}</p>@endif</div>
</section>
<div class="w-quick"><div class="wrap"><div class="box">
    @if (count($tabs) > 1)<div class="tablist" role="tablist" aria-label="{{ __('What would you like to do?') }}" hidden>@foreach ($tabs as $key => [$label, $icon])<button type="button" role="tab" id="tab-{{ $key }}" aria-controls="quick-{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i>{{ __($label) }}</button>@endforeach</div>@endif
    <div class="tab" id="quick-track" role="tabpanel" aria-label="{{ __('Track') }}"><form method="get" action="{{ $site->to('track') }}"><div class="line"><div><label class="form-label" for="quick-n">{{ __('Tracking numbers') }}</label><input class="form-control form-control-lg mono" id="quick-n" name="n" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="quick-n-hint" required></div><button class="btn btn-primary btn-lg">{{ __('Track') }}</button></div><div class="form-text" id="quick-n-hint">{{ __('Up to :max numbers, separated by commas or spaces.', ['max' => \App\Modules\Shipments\Http\TrackingController::MAX]) }}</div></form></div>
    @if ($rates)<div class="tab" id="quick-price" role="tabpanel" aria-label="{{ __('Price') }}"><form method="get" action="{{ $site->to('rates') }}"><div class="line four">
        <x-field id="quick-from" name="from_country" label="From" :options="$countries" /><x-field id="quick-to" name="to_country" label="To" :options="$countries" /><x-field id="quick-city" name="to_city" label="Destination city" optional /><x-field id="quick-weight" name="weight" label="Weight, kg" inputmode="decimal" />
        <button class="btn btn-primary">{{ __('See prices') }}</button></div></form></div>@endif
    @if ($book)<div class="tab" id="quick-send" role="tabpanel" aria-label="{{ __('Book') }}"><form method="get" action="{{ $site->to('book') }}"><div class="line four">
        <x-field id="send-from" name="from_city" label="Collect in" optional /><x-field id="send-city" name="to_city" label="Deliver to" optional /><x-field id="send-to" name="to_country" label="Country" :options="$countries" /><x-field id="send-weight" name="weight" label="Weight, kg" inputmode="decimal" optional />
        <button class="btn btn-primary">{{ __('Book now') }}</button></div></form></div>@endif
</div></div></div>
