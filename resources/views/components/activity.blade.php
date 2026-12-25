@props(['logs', 'company' => false])
@if ($logs->isEmpty())
    <x-empty icon="journal-text" :title="__('No activity yet')"><p>{{ __('Changes will be listed here as they happen.') }}</p></x-empty>
@else
    <ul class="log">
        @foreach ($logs as $log)
            <li><div>{{ $log->description }}<div class="soft small">{{ $log->actor_name }}@if ($company && $log->tenant) · <a href="{{ route('platform.tenants.show', $log->tenant) }}">{{ $log->tenant->name }}</a>@endif</div></div>
                <span class="soft small">@time($log->created_at, 'j M, H:i')</span></li>
        @endforeach
    </ul>
@endif
