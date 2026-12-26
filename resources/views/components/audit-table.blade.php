@props(['logs', 'filters', 'areas', 'timezone', 'action', 'platform' => false])
<div class="panel">
    <form class="filters" method="get" action="{{ $action }}">
        <div class="grow"><label class="form-label" for="q">{{ __('Search') }}</label><input class="form-control" id="q" name="q" type="search" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('Description or person') }}"></div>
        <div><label class="form-label" for="area">{{ __('Area') }}</label><select class="form-select" id="area" name="area"><option value="">{{ __('All areas') }}</option>
            @foreach ($areas as $key => $label)@if ($platform || ! in_array($key, ['plan', 'admin']))<option value="{{ $key }}" @selected(($filters['area'] ?? '') === $key)>{{ __($label) }}</option>@endif @endforeach</select></div>
        <div><label class="form-label" for="from">{{ __('From') }}</label><input class="form-control" type="date" id="from" name="from" value="{{ $filters['from'] ?? '' }}"></div>
        <div><label class="form-label" for="to">{{ __('To') }}</label><input class="form-control" type="date" id="to" name="to" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="d-flex gap-2"><button class="btn btn-plain">{{ __('Apply') }}</button>@if (array_filter($filters))<a class="btn" href="{{ $action }}">{{ __('Clear') }}</a>@endif</div>
    </form>
    @if ($logs->isEmpty())
        <x-empty icon="journal-text" :title="__('No entries match')"><p>{{ __('Try a wider date range or fewer words.') }}</p></x-empty>
    @else
        <table class="table table-stack">
            <thead><tr><th scope="col">{{ __('What happened') }}</th><th scope="col">{{ __('Who') }}</th>@if ($platform)<th scope="col">Company</th>@endif<th scope="col">{{ __('IP address') }}</th><th scope="col">{{ __('When') }} ({{ $timezone }})</th></tr></thead>
            <tbody>
            @foreach ($logs as $log)
                <tr>
                    <td class="wide">{{ $log->description }}
                        @if ($log->old_values || $log->new_values)
                            <details class="small"><summary class="soft">{{ __('Details') }}</summary>
                                <dl class="facts mt-1">
                                    @foreach (array_unique([...array_keys($log->old_values ?? []), ...array_keys($log->new_values ?? [])]) as $field)
                                        @php $show = fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ($v === null ? '–' : (is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v)); @endphp
                                        <dt>{{ str_replace('_', ' ', $field) }}</dt>
                                        <dd>@if (array_key_exists($field, $log->old_values ?? []))<del class="soft">{{ $show($log->old_values[$field]) }}</del> → @endif{{ $show($log->new_values[$field] ?? null) }}</dd>
                                    @endforeach
                                </dl></details>
                        @endif</td>
                    <td data-label="{{ __('Who') }}">{{ $log->actor_name }}</td>
                    @if ($platform)<td data-label="Company">@if ($log->tenant)<a href="{{ route('platform.tenants.show', $log->tenant) }}">{{ $log->tenant->name }}</a>@else<span class="soft">–</span>@endif</td>@endif
                    <td data-label="{{ __('IP address') }}" class="mono">{{ $log->ip_address ?? '–' }}</td>
                    <td data-label="{{ __('When') }}" class="num text-nowrap">@time($log->created_at)</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @if ($logs->hasPages())<div class="panel-foot">{{ $logs->links() }}</div>@endif
    @endif
</div>
