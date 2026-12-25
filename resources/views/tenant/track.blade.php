@php $brand = app(\App\Modules\Company\Brand::class)->current(); $countries = \App\Core\Support\Regions::countries(); @endphp
<x-layouts.base :title="__('Track a shipment')" body-class="site">
    <header class="site-head"><div class="wrap"><a class="site-brand" href="{{ route('tenant.track') }}"><x-brand-mark :brand="$brand" /></a></div></header>
    <main id="main" tabindex="-1"><div class="wrap track">
        <h1>{{ __('Track a shipment') }}</h1>
        <form method="get" class="track-form"><label class="form-label" for="n">{{ __('Tracking numbers') }}</label><div class="d-flex flex-wrap gap-2"><input class="form-control form-control-lg mono" id="n" name="n" value="{{ implode(', ', $asked) }}" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="n-hint"><button class="btn btn-primary btn-lg">{{ __('Track') }}</button></div><div class="form-text" id="n-hint">{{ __('Up to :max numbers, separated by commas or spaces.', ['max' => \App\Modules\Shipments\Http\TrackingController::MAX]) }}</div></form>
        @if ($tooMany)<div class="notice warn mb-3"><i class="bi bi-info-circle" aria-hidden="true"></i><p>{{ __('Only the first :max numbers are shown.', ['max' => \App\Modules\Shipments\Http\TrackingController::MAX]) }}</p></div>@endif
        <div class="stack">@foreach ($asked as $number)@php $s = $found->get($number); @endphp
            @if (! $s)<section class="panel"><div class="panel-body"><h2 class="mono">{{ $number }}</h2><p class="m-0">{{ __('We do not know this number. Check it against your receipt or label.') }}</p></div></section>
            @else @php $last = $s->events->last(); $public = $statuses[$last->to_status ?? 'booked'] ?? null; @endphp
            <section class="panel"><div class="panel-head"><div><h2 class="mono">{{ $number }}</h2><span class="soft">{{ $s->origin->city }} → {{ $s->destination->city ?? $countries[$s->receiver_country] ?? '' }}</span></div>@if ($public)<x-tag :tone="$public->category->tone()">{{ $public->public_label }}</x-tag>@endif</div><div class="panel-body">
                @if ($s->delivered_at && $last?->category->value === 'delivered')<p>{{ __('Delivered on') }} <strong>@time($s->delivered_at)</strong></p>@elseif (! $s->closed_at && $s->expected_delivery_at?->isFuture())<p>{{ __('Expected by') }} <strong>@time($s->expected_delivery_at, 'l j F')</strong></p>@endif
                <ol class="timeline">@foreach ($s->events->reverse() as $e)<li @class(['now' => $loop->first])><div class="t-head"><strong>{{ $statuses[$e->to_status]->public_label ?? __($e->category->label()) }}</strong><span class="num soft">@time($e->occurred_at)</span></div>@if ($e->branch && ! in_array($e->category->value, ['booked', 'cancelled'], true))<div class="soft small">{{ $e->branch->city }}</div>@endif</li>@endforeach</ol></div></section>@endif
        @endforeach</div>
    </div></main>
    <footer class="site-foot"><div class="wrap d-flex flex-wrap justify-content-between align-items-center gap-3"><span>{{ $brand['name'] }}@unless ($brand['whiteLabel']) · {{ __('Powered by :name', ['name' => $platformName]) }}@endunless</span><button type="button" class="btn btn-sm" data-theme-toggle><i class="bi bi-circle-half" aria-hidden="true"></i>{{ __('Dark mode') }}</button></div></footer>
</x-layouts.base>
