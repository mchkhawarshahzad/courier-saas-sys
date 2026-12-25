<x-layouts.panel :title="__('Dashboard')">
    <x-page-head :title="$tenant->name">
        @can('users.create')<a class="btn btn-primary" href="{{ route('tenant.staff.create') }}"><i class="bi bi-person-plus" aria-hidden="true"></i>{{ __('Invite staff') }}</a>@endcan
    </x-page-head>
    <div class="split">
        <div class="stack">
            @if ($setup)
                <section class="panel"><div class="panel-head"><h2>{{ __('Finish setting up') }}</h2>@can('settings.update')<a class="btn btn-sm btn-primary" href="{{ route('tenant.setup') }}">{{ __('Continue') }}</a>@endcan</div><div class="panel-body py-2">
                    <ol class="steps">@foreach ($setup as $key => $step)@php $done = \App\Modules\Company\SetupProgress::isDone($tenant, $key); @endphp
                        <li @class(['done' => $done])><span class="mark">@if ($done)<i class="bi bi-check" aria-hidden="true"></i><span class="visually-hidden">{{ __('Done') }}</span>@else{{ $loop->iteration }}@endif</span><div>@can('settings.update')<a href="{{ route('tenant.setup', $key) }}">{{ $step['title'] }}</a>@else{{ $step['title'] }}@endcan<div class="soft small">{{ $step['text'] }}</div></div></li>@endforeach</ol></div></section>
            @endif
            <section class="panel"><div class="panel-head"><h2>{{ __('Team') }}</h2>@can('users.view')<a href="{{ route('tenant.staff.index') }}">{{ __('All staff') }}</a>@endcan</div>
                <div class="figures">@foreach ([['Active', $staff->active, 'active'], ['Invited', $staff->invited, 'invited'], ['Deactivated', $staff->inactive, 'inactive']] as [$label, $value, $state])
                    <div class="figure-cell border-bottom-0">@can('users.view')<a href="{{ route('tenant.staff.index', ['state' => $state]) }}">@endcan<div class="label">{{ __($label) }}</div><div class="value num">{{ (int) $value }}</div>@can('users.view')</a>@endcan</div>@endforeach</div></section>
            @if ($activity !== null)<section class="panel"><div class="panel-head"><h2>{{ __('Recent activity') }}</h2><a href="{{ route('tenant.audit') }}">{{ __('Audit log') }}</a></div><x-activity :logs="$activity" /></section>@endif
        </div>
        <div class="stack">
            @can('subscription.view')
            <section class="panel"><div class="panel-head"><h2>{{ __('Subscription') }}</h2><a href="{{ route('tenant.subscription') }}">{{ __('Details') }}</a></div><div class="panel-body">
                <div class="d-flex justify-content-between align-items-center mb-3"><strong>{{ $subscription->plan->name }}</strong><x-tag :tone="$subscription->status->tone()">{{ __($subscription->status->label()) }}</x-tag></div>
                @foreach ($usage as $u)<x-meter :label="$u['label']" :used="$u['used']" :limit="$u['limit']" :unit="$u['unit']" />@endforeach
                @if ($subscription->deadline())<p class="soft small m-0">{{ $subscription->status === \App\Modules\Billing\Enums\SubscriptionStatus::Trialing ? __('Trial ends') : __('Current period ends') }} @time($subscription->deadline(), 'j F Y')</p>@endif
            </div></section>
            @endcan
            <section class="panel"><div class="panel-head"><h2>{{ __('Your access') }}</h2></div><div class="panel-body">
                @php $user = auth()->user(); @endphp
                <p class="mb-1">{{ $user->isSupport() ? __('Platform support') : $user->roles->pluck('name')->join(', ') }}</p>
                <p class="soft small m-0">{{ $user->permissionKeys() ? __('Your role decides which pages you see in the menu.') : __('Your role has no office pages yet. Its screens arrive with the shipment and rider modules.') }}</p>
            </div></section>
        </div>
    </div>
</x-layouts.panel>
