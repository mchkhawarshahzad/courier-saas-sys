<x-layouts.panel title="Failed jobs">
    <x-page-head title="System" />
    @include('platform.system._tabs')
    <section class="panel"><div class="panel-head"><h2>Failed jobs</h2>@if ($jobs->isNotEmpty())<form method="post" action="{{ route('platform.system.jobs.update', 'all') }}" data-confirm="Try all of them again?" data-confirm-text="Do this when the cause is solved." data-confirm-button="Try all again">@csrf<input type="hidden" name="action" value="retry"><button class="btn btn-sm btn-plain">Try all again</button></form>@endif</div>
        @if ($jobs->isEmpty())<x-empty icon="check2-circle" title="No failed jobs"><p>Work in the background that failed every time it was tried shows here for 30 days.</p></x-empty>
        @else<table class="table table-stack"><thead><tr><th scope="col">Job</th><th scope="col">Reason</th><th scope="col">Failed</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
            @foreach ($rows as $j)<tr><td><strong>{{ $j['name'] }}</strong><div class="soft small">{{ $j['queue'] }}</div></td><td class="text-break" data-label="Reason">{{ $j['reason'] }}</td><td data-label="Failed">@time(\Illuminate\Support\Carbon::parse($j['at']))</td>
                <td class="end"><form class="d-inline-flex gap-2" method="post" action="{{ route('platform.system.jobs.update', $j['uuid']) }}">@csrf<button class="btn btn-sm btn-plain" name="action" value="retry">Try again</button><button class="btn btn-sm btn-bad" name="action" value="forget">Drop</button></form></td></tr>@endforeach
        </tbody></table>@if ($jobs->hasPages())<div class="panel-foot">{{ $jobs->links() }}</div>@endif @endif</section>
</x-layouts.panel>
