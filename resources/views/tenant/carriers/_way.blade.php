{{-- What the carrier of this parcel reported, for its sender and receiver. --}}
@php $way = $s->carrierEvents->reject(fn ($e) => in_array($e->group, ['booked', 'cancelled'], true)); @endphp
@if ($way->isNotEmpty())<h3 class="h6 mt-4">{{ __('On the way with our partner') }}</h3><ol class="timeline">@foreach ($way->reverse() as $e)<li><div class="t-head"><span>{{ __($e->words) }}</span><span class="num soft">@time($e->happened_at)</span></div>@if ($e->place)<div class="soft small">{{ $e->place }}</div>@endif</li>@endforeach</ol>@endif
