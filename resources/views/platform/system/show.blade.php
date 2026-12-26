<x-layouts.panel title="System">
    <x-page-head title="System" />
    @include('platform.system._tabs')
    @php $names = ['database' => 'Database', 'cache' => 'Cache', 'storage' => 'Files', 'scheduler' => 'Scheduler', 'queue' => 'Background work', 'backup' => 'Backup']; $sum = fn ($b) => $b >= 1073741824 ? number_format($b / 1073741824, 1).' GB' : number_format($b / 1048576, 1).' MB'; @endphp
    <div class="stack">
        <div class="panel figures">
            <div class="figure-cell"><div class="label">Open faults</div><div class="value num"><a href="{{ route('platform.system.faults') }}">{{ number_format($faults) }}</a></div></div>
            <div class="figure-cell"><div class="label">Failed jobs</div><div class="value num"><a href="{{ route('platform.system.jobs') }}">{{ number_format($failed) }}</a></div></div>
            @foreach ($checks as $key => $state)<div class="figure-cell"><div class="label">{{ $names[$key] }}</div><div class="mt-2"><x-tag :tone="$state === 'ok' ? 'good' : 'bad'">{{ $state === 'ok' ? 'Working' : 'Not working' }}</x-tag></div></div>@endforeach
        </div>
        <section class="panel"><div class="panel-head"><h2>Backups</h2><form method="post" action="{{ route('platform.system.backup') }}">@csrf<button class="btn btn-sm btn-plain">Back up now</button></form></div>
            <div class="panel-body">
                @if ($trouble)<div class="notice bad mb-3"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><p>{{ $trouble }}</p></div>@endif
                @if ($local)<div class="notice warn mb-3"><i class="bi bi-hdd" aria-hidden="true"></i><p>Copies are kept on this server only. If the server is lost, they are lost with it. Name another disk in BACKUP_DISK.</p></div>@endif
                @unless ($keeps['password'])<div class="notice warn mb-3"><i class="bi bi-unlock" aria-hidden="true"></i><p>Copies are not encrypted. Set BACKUP_PASSWORD, and keep it somewhere else too.</p></div>@endunless
                <p class="mb-0">Every night. Kept: all of the last {{ $keeps['keep_days'] }} days, then one a week for {{ $keeps['keep_weeks'] }} weeks. Every Sunday the newest is restored on trial, and its books and files are checked.</p></div>
            @if ($backups->isEmpty())<x-empty icon="archive" title="No backup yet" />
            @else<table class="table table-stack fit"><thead><tr><th scope="col">Made</th><th scope="col">State</th><th scope="col" class="end">Database</th><th scope="col" class="end">New files</th><th scope="col">Trial restore</th></tr></thead><tbody>
                @foreach ($backups as $b)<tr><td>@time($b->created_at)@if ($b->problem)<div class="small text-danger">{{ Str::limit($b->problem, 200) }}</div>@endif</td>
                    <td data-label="State"><x-tag :tone="['done' => 'good', 'failed' => 'bad', 'running' => 'info'][$b->state] ?? 'mute'">{{ ['done' => 'Done', 'failed' => 'Failed', 'running' => 'Running', 'pruned' => 'Expired'][$b->state] }}</x-tag></td>
                    <td class="end num" data-label="Database">{{ $b->size ? $sum($b->size) : '–' }}</td><td class="end num" data-label="New files">{{ number_format($b->files) }}</td>
                    <td data-label="Trial restore">@if ($b->checked_at)<x-tag tone="good">Passed</x-tag> <span class="soft small">@time($b->checked_at)</span>@elseif ($b->check_result)<x-tag tone="bad">Not passed</x-tag><div class="small">{{ $b->check_result }}</div>@else<span class="soft">Not tried</span>@endif</td></tr>@endforeach
            </tbody></table>@endif</section>
    </div>
</x-layouts.panel>
