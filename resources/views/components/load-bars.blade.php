{{-- How full a run is against its vehicle and the company's limit. --}}
@props(['load'])
@foreach ([['Stops', $load['stops'], $load['max_stops'], ''], ['Weight', $load['kg'], $load['max_kg'], ' kg'], ['Pieces', $load['pieces'], $load['max_pieces'], '']] as [$label, $value, $max, $unit])
    <div class="mb-2"><div class="d-flex justify-content-between small"><span>{{ __($label) }}</span><span class="num"><bdi>{{ rtrim(rtrim(number_format($value, 1), '0'), '.') }}@if ($max !== null) / {{ rtrim(rtrim(number_format($max, 1), '0'), '.') }}@endif{{ $unit }}</bdi></span></div>
        @if ($max !== null)<div @class(['meter', 'warn' => $value > $max * .85 && $value <= $max, 'bad' => $value > $max])><span style="width:{{ $max > 0 ? min(100, round($value / $max * 100)) : 0 }}%"></span></div>@endif</div>
@endforeach
