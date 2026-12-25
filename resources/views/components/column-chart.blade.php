{{-- One series over time. Values are also in a table for screen readers and for anyone who opens it. --}}
@props(['data', 'unit', 'period'])
@php $every = (int) ceil(count($data) / 6); $max = max(1, max(array_column($data, 'value'))); $peak = array_search(max(array_column($data, 'value')), array_column($data, 'value'), true); @endphp
<div class="columns" role="group" aria-label="{{ $unit }}">
    @foreach ($data as $i => $point)
        <div class="slot" tabindex="0" role="img" aria-label="{{ $point['label'] }}: {{ $point['value'] }}" data-tip="{{ $period }} {{ $point['label'] }}: {{ $point['value'] }}">
            @if ($point['value'] > 0 && ($i === $peak || $loop->last))<span class="cap num">{{ $point['value'] }}</span>@endif
            <span class="bar" style="height:{{ round($point['value'] / $max * 86, 1) }}%"></span>
        </div>
    @endforeach
</div>
<div class="columns-axis" aria-hidden="true">@foreach ($data as $i => $point)<span>{{ $i % $every === 0 ? $point['label'] : '' }}</span>@endforeach</div>
<details class="mt-2"><summary class="soft small">Show as table</summary>
    <table class="table mt-2"><thead><tr><th scope="col">{{ $period }}</th><th scope="col" class="end">{{ $unit }}</th></tr></thead>
        <tbody>@foreach ($data as $point)<tr><td>{{ $point['label'] }}</td><td class="end num">{{ $point['value'] }}</td></tr>@endforeach</tbody></table>
</details>
