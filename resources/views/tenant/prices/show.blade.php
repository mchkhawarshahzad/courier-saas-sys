@php $may = auth()->user()->hasPermission('pricing.manage'); $tones = ['draft' => 'warn', 'current' => 'ok', 'scheduled' => 'info', 'retired' => null]; $draft = $card->draft(); @endphp
<x-layouts.panel :title="$card->name">
    <x-page-head :title="$card->name" :back="route('tenant.prices.index')" :back-label="__('Prices')" :text="($card->merchant ? __('Contract of :name', ['name' => $card->merchant->business_name]) : __('For everyone without a contract')).' · '.$card->currency">
        @if ($may)<form method="post" action="{{ route('tenant.prices.active', $card) }}">@csrf @method('put')<input type="hidden" name="active" value="{{ $card->is_active ? 0 : 1 }}"><button class="btn btn-plain">{{ $card->is_active ? __('Stop using') : __('Use again') }}</button></form>
            <form method="post" action="{{ route('tenant.prices.draft', $card) }}">@csrf<button class="btn btn-primary">{{ $draft ? __('Open the draft') : __('Change prices') }}</button></form>@endif</x-page-head>
    <div class="split">
        <div class="stack">@if ($current)@include('tenant.prices._prices', ['version' => $current])@else<section class="panel"><x-empty icon="tags" :title="__('Nothing published')"><p>{{ __('Publish a version and new bookings use its prices from the day you choose.') }}</p></x-empty></section>@endif</div>
        <section class="panel"><div class="panel-head"><h2>{{ __('Versions') }}</h2></div><ul class="log">@foreach ($card->versions as $v)<li><div><a class="main" href="{{ route('tenant.prices.version', $v) }}">{{ __('Version :n', ['n' => $v->version]) }}</a> <x-tag :tone="$tones[$v->state()]">{{ __($v::STATES[$v->state()]) }}</x-tag>
            <div class="soft">@if ($v->status === 'draft'){{ __('Not published') }}@else{{ $v->effective_from?->isoFormat('LL') ?? __('From the start') }} – {{ $v->effective_to?->isoFormat('LL') ?? __('open') }}@if ($v->publisher), {{ $v->publisher->name }}@endif @endif</div>@if ($v->note)<div>{{ $v->note }}</div>@endif</div></li>@endforeach</ul></section>
    </div>
</x-layouts.panel>
