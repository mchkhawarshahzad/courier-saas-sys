@php $url = $site->link($c['link'] ?? null); @endphp
@if ($url || empty($c['link']))<section class="w-band w-cta"><div class="wrap"><div><h2>{{ $site->fill($c['heading']) }}</h2>@if (! empty($c['text']))<p>{{ $site->fill($c['text']) }}</p>@endif</div>@if ($url && ! empty($c['button']))<a class="btn btn-invert" href="{{ $url }}">{{ $site->fill($c['button']) }}</a>@endif</div></section>@endif
