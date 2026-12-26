{{-- Who and where, with what a phone can do with it. --}}
@props(['stop'])
@php $p = $stop->place(); $s = $stop->shipment; $to = $p['position'] ? implode(',', $p['position']) : implode(', ', $p['lines']); @endphp
<section class="panel"><div class="panel-body">
    <div class="fw-semibold fs-5">{{ $p['name'] }}</div>@if ($p['company'])<div>{{ $p['company'] }}</div>@endif
    @foreach ($p['lines'] as $line)<div><bdi>{{ $line }}</bdi></div>@endforeach
    @if ($p['window'])<div class="mt-1"><i class="bi bi-clock" aria-hidden="true"></i> <bdi class="num">{{ $p['window'] }}</bdi></div>@endif
    @if ($s?->instructions)<div class="notice mt-3"><i class="bi bi-chat-left-text" aria-hidden="true"></i><p>{{ $s->instructions }}</p></div>@endif
    <div class="d-flex flex-wrap gap-2 mt-3"><a class="btn btn-plain" href="tel:{{ preg_replace('/[^+\d]/', '', $p['phone']) }}"><i class="bi bi-telephone" aria-hidden="true"></i><bdi dir="ltr">{{ $p['phone'] }}</bdi></a>
        <a class="btn btn-plain" target="_blank" rel="noopener" href="https://www.openstreetmap.org/directions?to={{ rawurlencode($to) }}"><i class="bi bi-sign-turn-right" aria-hidden="true"></i>{{ __('Directions') }}</a></div>
</div>@if ($s)<div class="panel-foot soft"><span class="mono">{{ $s->tracking_no }}</span><span>{{ trans_choice('{1} 1 piece|[2,*] :count pieces', $s->piece_count) }}</span>@if ($s->is_priority)<x-tag tone="warn">{{ __('Priority') }}</x-tag>@endif @if ($stop->kind === 'delivery' && ! $s->dueOnDelivery()->isZero())<strong class="num"><bdi>{{ __('collect :amount', ['amount' => $s->dueOnDelivery()]) }}</bdi></strong>@endif</div>@endif</section>
