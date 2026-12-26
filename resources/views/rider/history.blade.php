<x-layouts.rider :title="__('Earlier runs')">
    <x-page-head :title="__('Earlier runs')" />
    <section class="panel">@if ($runs->isEmpty())<x-empty icon="clock-history" :title="__('No finished runs yet')"><p>{{ __('A run appears here when you have finished it.') }}</p></x-empty>@else<ul class="log">@foreach ($runs as $r)<li><div><a class="fw-medium" href="{{ route('tenant.rider.runs.show', $r) }}">{{ $r->date->translatedFormat('l j F') }}</a><div class="soft small mono">{{ $r->number }}</div></div><span class="num">{{ __(':n of :total done', ['n' => $r->done, 'total' => $r->total]) }}</span></li>@endforeach</ul>@if ($runs->hasPages())<div class="panel-foot">{{ $runs->links() }}</div>@endif @endif</section>
</x-layouts.rider>
