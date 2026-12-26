@props(['map', 'names' => false])
<svg class="net" viewBox="0 0 {{ \App\Modules\Website\NetworkMap::WIDTH }} {{ \App\Modules\Website\NetworkMap::HEIGHT }}" preserveAspectRatio="xMidYMid meet" @if ($names) role="img" aria-label="{{ __('Map of our branch cities') }}" @else aria-hidden="true" @endif>
    @foreach ($map['lines'] as $line)<path d="{{ $line }}" />@endforeach
    @foreach ($map['nodes'] as $n)<circle cx="{{ $n['x'] }}" cy="{{ $n['y'] }}" r="{{ $n['hub'] ? 8 : 5 }}" @class(['hub' => $n['hub']]) />@if ($names && $loop->index < 24)<text x="{{ $n['label'][0] }}" y="{{ $n['label'][1] }}" text-anchor="{{ $n['label'][2] }}" direction="ltr">{{ $n['city'] }}</text>@endif @endforeach
</svg>
