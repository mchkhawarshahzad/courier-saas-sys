<x-layouts.panel title="Faults">
    <x-page-head title="System" />
    @include('platform.system._tabs')
    <section class="panel"><div class="panel-head"><h2>{{ $solved ? 'Solved faults' : 'Open faults' }}</h2><a class="btn btn-sm btn-plain" href="{{ route('platform.system.faults', $solved ? [] : ['solved' => 1]) }}">{{ $solved ? 'Show open ones' : 'Show solved ones' }}</a></div>
        @if ($issues->isEmpty())<x-empty icon="check2-circle" title="Nothing here"><p>Errors of the software show here, one line for each kind. What people typed is left out.</p></x-empty>
        @else<table class="table table-stack"><thead><tr><th scope="col">Fault</th><th scope="col" class="end">Times</th><th scope="col">First</th><th scope="col">Last</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
            @foreach ($issues as $i)<tr><td><strong class="text-break">{{ $i->title }}</strong><div class="mono small text-break">{{ $i->place }}</div><details class="small"><summary>Where</summary><pre class="mono small mb-0 mt-1" style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $i->details }}</pre></details></td>
                <td class="end num" data-label="Times">{{ number_format($i->times) }}</td><td data-label="First">@time($i->first_at)</td><td data-label="Last">@time($i->last_at)</td>
                <td class="end">@unless ($solved)<form method="post" action="{{ route('platform.system.faults.solve', $i) }}">@csrf @method('put')<button class="btn btn-sm btn-plain">Solved</button></form>@endunless</td></tr>@endforeach
        </tbody></table>@if ($issues->hasPages())<div class="panel-foot">{{ $issues->links() }}</div>@endif @endif</section>
</x-layouts.panel>
