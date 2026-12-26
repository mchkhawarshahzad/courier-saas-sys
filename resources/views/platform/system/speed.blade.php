<x-layouts.panel title="Speed">
    <x-page-head title="System"><form method="get"><label class="visually-hidden" for="hours">Period</label><select class="form-select" id="hours" name="hours" data-autosubmit>@foreach ([24 => 'Last 24 hours', 168 => 'Last 7 days', 720 => 'Last 30 days'] as $h => $l)<option value="{{ $h }}" @selected($hours === $h)>{{ $l }}</option>@endforeach</select></form></x-page-head>
    @include('platform.system._tabs')
    <div class="stack">
        @unless ($measured)<div class="notice warn"><i class="bi bi-stopwatch" aria-hidden="true"></i><p>Times of pages are counted in Redis, which is not in use here.</p></div>@endunless
        <section class="panel"><div class="panel-head"><h2>Slowest pages</h2></div>
            @if ($pages === [])<x-empty icon="stopwatch" title="Nothing measured in this period" />
            @else<table class="table table-stack"><thead><tr><th scope="col">Page</th><th scope="col" class="end">Opened</th><th scope="col" class="end">Average</th><th scope="col" class="end">95 of 100 within</th><th scope="col" class="end">Failed</th></tr></thead><tbody>
                @foreach ($pages as $p)<tr><td class="mono text-break">{{ $p['route'] }}</td><td class="end num" data-label="Opened">{{ number_format($p['requests']) }}</td><td class="end num" data-label="Average">{{ number_format($p['average']) }} ms</td>
                    <td class="end num" data-label="95 of 100 within">@if ($p['p95'] === null || $p['p95'] > 800)<x-tag tone="warn">{{ $p['p95'] ? number_format($p['p95']).' ms' : 'More than 3 s' }}</x-tag>@else{{ $p['p95'] }} ms @endif</td><td class="end num" data-label="Failed">{{ number_format($p['failures']) }}</td></tr>@endforeach
            </tbody></table>@endif</section>
        <section class="panel"><div class="panel-head"><h2>Slow queries</h2></div>
            @if ($queries->isEmpty())<x-empty icon="database-check" title="None"><p>Queries that take longer than {{ config('monitoring.slow_query') }} ms in a page show here, without the values they were asked with.</p></x-empty>
            @else<table class="table table-stack"><thead><tr><th scope="col">Query</th><th scope="col" class="end">Times</th><th scope="col" class="end">Longest</th><th scope="col">Last</th></tr></thead><tbody>
                @foreach ($queries as $q)<tr><td><div class="mono small text-break">{{ Str::limit($q->title, 300) }}</div><div class="soft small">{{ $q->place }}</div></td><td class="end num" data-label="Times">{{ number_format($q->times) }}</td><td class="end num" data-label="Longest">{{ number_format((int) $q->worst_ms) }} ms</td><td data-label="Last">@time($q->last_at)</td></tr>@endforeach
            </tbody></table>@endif</section>
    </div>
</x-layouts.panel>
