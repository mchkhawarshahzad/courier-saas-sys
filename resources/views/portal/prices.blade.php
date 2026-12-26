<x-layouts.panel :title="__('Prices')">
    <x-page-head :title="__('Prices')" :text="$taxes->isNotEmpty() ? __('Without tax. The price of a booking is shown before you confirm it.') : __('The price of a booking is shown before you confirm it.')" />
    @if ($versions->isEmpty())<section class="panel"><x-empty icon="tags" :title="__('No price list yet')"><p>{{ __('Ask us for the prices that count for you.') }}</p></x-empty></section>@endif
    @foreach ($versions as $v)@php $card = $v->getRelation('card'); @endphp<div class="stack mb-4"><h2 class="h5 m-0">{{ $card->merchant_id ? __('Your contract prices') : __('Our prices for everyone') }} <span class="soft fw-normal">{{ $card->currency }}@if ($v->effective_from), {{ __('since') }} {{ $v->effective_from->isoFormat('LL') }}@endif</span></h2>@include('tenant.prices._prices', ['version' => $v])</div>@endforeach
</x-layouts.panel>
