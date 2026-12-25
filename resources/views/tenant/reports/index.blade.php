@inject('area', 'App\Modules\Identity\Http\AuthArea')
<x-layouts.panel :title="__('Reports')">
    <x-page-head :title="__('Reports')" />
    <div class="split">
        @php [$money, $work] = collect($reports)->partition(fn ($r) => str_contains($r::class, 'Money')); @endphp<div class="stack">@foreach (array_filter(['Shipments and work' => $work, 'Money' => $money], fn ($list) => $list->isNotEmpty()) as $heading => $list)<section class="panel">@if ($money->isNotEmpty())<div class="panel-head"><h2>{{ __($heading) }}</h2></div>@endif<ul class="log">@foreach ($list as $r)<li><div><a href="{{ $area->route('reports.show', $r->key()) }}" class="fw-medium">{{ __($r->title()) }}</a><div class="soft small">{{ __($r->text()) }}</div></div></li>@endforeach</ul></section>@endforeach</div>
        @if ($exports !== null)<section class="panel" @if ($exports->contains('status', 'queued')) data-refresh="4" @endif><div class="panel-head"><h2>{{ __('Your exports') }}</h2></div>
            @if ($exports->isEmpty())<div class="panel-body soft">{{ __('Open a report and choose CSV, Excel or PDF. Files stay here for :n days.', ['n' => \App\Modules\Reports\BuildReportExport::KEEP_DAYS]) }}</div>
            @else<ul class="log">@foreach ($exports as $e)<li><div>{{ __($reports[$e->report]->title() ?? $e->report) }} <span class="soft">{{ \App\Modules\Reports\Models\ReportExport::FORMATS[$e->format] }}</span><div class="soft small">@if ($e->status === 'failed')<span style="color:var(--bad)">{{ $e->failure }}</span>@elseif ($e->status === 'ready'){{ trans_choice('{1} 1 row|[0,*] :count rows', $e->row_count) }} · {{ __('until') }} @time($e->expires_at, 'j M')@else{{ __('Being made…') }}@endif</div></div>
                @if ($e->file)<a class="btn btn-sm btn-plain align-self-center" href="{{ $area->route('reports.download', $e) }}" aria-label="{{ __('Download :file', ['file' => $e->file->original_name]) }}"><i class="bi bi-download" aria-hidden="true"></i>{{ __('Download') }}</a>@endif</li>@endforeach</ul>@endif</section>@endif
    </div>
</x-layouts.panel>
