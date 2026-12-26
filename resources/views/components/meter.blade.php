@props(['label', 'used', 'limit', 'unit' => null])
@php
    $share = $limit ? min(100, $used / $limit * 100) : ($limit === 0 ? 100 : 0);
    $tone = $limit !== null && $share >= 100 ? 'bad' : ($share >= 80 ? 'warn' : '');
@endphp
<div class="mb-3">
    <div class="d-flex justify-content-between gap-2 mb-1"><span>{{ __($label) }}</span>
        <span class="num soft">{{ number_format($used) }} {{ $limit === null ? '· '.__('unlimited') : __('of').' '.number_format($limit) }}{{ $unit ? ' '.$unit : '' }}</span></div>
    @if ($limit !== null)<div class="meter {{ $tone }}" role="meter" aria-label="{{ __($label) }}" aria-valuemin="0" aria-valuemax="{{ max($limit, 1) }}" aria-valuenow="{{ min($used, max($limit, 1)) }}"><span style="width:{{ round($share, 1) }}%"></span></div>@endif
</div>
