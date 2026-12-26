<x-layouts.panel :title="__('Dashboard')">
    <x-page-head :title="$tenant->name">
        @if ($shipping && $shipping['started'])@can('shipments.create')<a class="btn btn-primary" href="{{ route('tenant.shipments.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Book a shipment') }}</a>@endcan
        @else @can('users.create')<a class="btn btn-primary" href="{{ route('tenant.staff.create') }}"><i class="bi bi-person-plus" aria-hidden="true"></i>{{ __('Invite staff') }}</a>@endcan @endif
    </x-page-head>
    @if ($shipping && $shipping['started'])
        @php $range = ['from' => $shipping['period']['from'], 'to' => $shipping['period']['to']]; $standing = $shipping['standing']; @endphp
        <div class="stack mb-4">
            <section class="panel"><div class="panel-head"><h2>{{ __('Shipments booked in the last :n days', ['n' => $shipping['days']]) }}</h2>
                <form method="get" class="d-flex gap-2"><input type="hidden" name="per" value=""><label class="visually-hidden" for="days">{{ __('Period') }}</label><select class="form-select form-select-sm" id="days" name="days" data-autosubmit>@foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year'] as $v => $l)<option value="{{ $v }}" @selected($shipping['days'] === $v)>{{ __($l) }}</option>@endforeach</select></form></div>
                <div class="figures">
                    <div class="figure-cell"><a href="{{ route('tenant.shipments.index', $range) }}"><div class="label">{{ __('All booked') }}</div><div class="value num">{{ number_format($standing['total']) }}</div></a></div>
                    <div class="figure-cell"><div class="label">{{ __('Collected by riders') }}</div><div class="value num">{{ number_format($shipping['collected']) }}</div></div>
                    @foreach (\App\Modules\Shipments\Enums\StatusCategory::groups() as $key => $group)<div class="figure-cell"><a href="{{ route('tenant.shipments.index', [...$range, 'group' => $key]) }}"><div class="label">{{ __($group['label']) }}</div><div class="value num">{{ number_format($standing['groups'][$key]) }}</div></a></div>@endforeach
                </div></section>
            @if ($shipping['money'])<section class="panel"><div class="panel-head"><h2>{{ __('Money in the last :n days', ['n' => $shipping['days']]) }}</h2>@can('cash.view')<a href="{{ route('tenant.cash.index') }}">{{ __('Cash desk') }}</a>@endcan</div><div class="figures money">@foreach ($shipping['money'] as $m)<div class="figure-cell">@can('reports.view')<a href="{{ route('tenant.reports.show', ['report' => $m['report'], ...$range]) }}">@endcan<div class="label">{{ __($m['label']) }}</div><div class="value num">{{ $m['value'] }}</div>@can('reports.view')</a>@endcan</div>@endforeach</div></section>@endif
            <div class="split">
                <section class="panel"><div class="panel-head"><h2>{{ __('Booked and delivered') }}</h2><nav class="d-flex gap-3" aria-label="{{ __('Group by') }}">@foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $v => $l)@continue($v === 'day' && $shipping['days'] === 365)<a href="{{ route('tenant.dashboard', ['days' => $shipping['days'], 'per' => $v]) }}" @if ($shipping['per'] === $v) aria-current="true" class="text-reset fw-medium text-decoration-none" @endif>{{ __($l) }}</a>@endforeach</nav></div>
                    <div class="panel-body">@foreach (['booked' => 'Shipments booked', 'delivered' => 'Shipments delivered'] as $key => $label)<div @class(['mb-4' => $loop->first])><h3>{{ __($label) }} <span class="soft fw-normal num">{{ number_format(array_sum(array_column($shipping['series'][$key], 'value'))) }}</span></h3><x-column-chart :data="$shipping['series'][$key]" :unit="__($label)" :period="__(ucfirst($shipping['per']))" /></div>@endforeach</div></section>
                <section class="panel"><div class="panel-head"><h2>{{ __('Needs attention') }}</h2></div>
                    @if (array_sum($shipping['alerts']) === 0)<div class="panel-body soft">{{ __('Nothing is late or stuck.') }}</div>
                    @else<ul class="log">@foreach (array_filter($shipping['alerts']) as $key => $n)<li><a href="{{ route('tenant.shipments.index', ['alert' => $key]) }}">{{ __(\App\Modules\Shipments\ShipmentFilters::ALERTS[$key]) }}</a><strong class="num">{{ number_format($n) }}</strong></li>@endforeach</ul>@endif</section>
            </div>
            @if ($shipping['riders'] && auth()->user()->hasPermission('riders.view'))@php $columns = array_diff_key((new \App\Modules\Reports\Reports\RiderPerformance)->columns(), ['returned' => 1, 'per_hour' => 1]); @endphp<section class="panel"><div class="panel-head"><h2>{{ __('Riders') }}</h2><nav class="d-flex gap-3" aria-label="{{ __('Riders') }}">@can('dispatch.view')<a href="{{ route('tenant.dispatch.map') }}">{{ __('Live map') }}</a>@endcan @can('reports.view')<a href="{{ route('tenant.reports.show', ['report' => 'riders', ...$range]) }}">{{ __('Full report') }}</a>@endcan</nav></div><table class="table table-hover table-stack"><thead><tr>@foreach ($columns as $k => $c)<th scope="col" @class(['end' => ! in_array($k, ['rider', 'branch_name'], true)])>{{ __($c[0]) }}</th>@endforeach</tr></thead><tbody>@foreach ($shipping['riders'] as $row)<tr>@foreach ($columns as $k => $c)<td @class(['end num' => ! in_array($k, ['rider', 'branch_name'], true)]) data-label="{{ __($c[0]) }}">@if ($k === 'rider')<a class="main" href="{{ route('tenant.riders.show', $row['_rider']) }}">{{ $row[$k] }}</a>@else{{ $row[$k] ?? '–' }}@endif</td>@endforeach</tr>@endforeach</tbody></table></section>@endif
            @if (count($shipping['branches']) > 1)<section class="panel"><div class="panel-head"><h2>{{ __('Branches') }}</h2>@can('reports.view')<a href="{{ route('tenant.reports.show', ['report' => 'branches', ...$range]) }}">{{ __('Full report') }}</a>@endcan</div><table class="table table-hover table-stack"><thead><tr>@foreach ($branchColumns as $k => $c)<th scope="col" @class(['end' => $k !== 'branch'])>{{ __($c[0]) }}</th>@endforeach</tr></thead><tbody>@foreach ($shipping['branches'] as $row)<tr>@foreach ($branchColumns as $k => $c)<td @class(['end num' => $k !== 'branch', 'main' => $k === 'branch']) data-label="{{ __($c[0]) }}">{{ is_int($row[$k]) ? number_format($row[$k]) : ($row[$k] ?? '–') }}</td>@endforeach</tr>@endforeach</tbody></table></section>@endif
            <p class="soft small m-0">{{ __('Figures from') }} @time(\Illuminate\Support\Carbon::parse($shipping['at']), 'H:i'). {{ __('They are counted again every minute.') }}</p>
        </div>
    @elseif ($shipping)
        <section class="panel mb-4"><x-empty icon="box-seam" :title="$shipping['hasBranch'] ? __('Ready for the first shipment') : __('Start with a branch')"><p>{{ $shipping['hasBranch'] ? __('Figures and charts appear here as soon as shipments are booked.') : __('Shipments are booked from a branch. Add your first office, then set your rates.') }}</p>
            <div class="d-flex flex-wrap gap-2 justify-content-center">@if (! $shipping['hasBranch'])@can('branches.manage')<a class="btn btn-primary" href="{{ route('tenant.branches.create') }}">{{ __('Add a branch') }}</a>@endcan @else @can('shipments.create')<a class="btn btn-primary" href="{{ route('tenant.shipments.create') }}">{{ __('Book a shipment') }}</a>@endcan @endif @can('pricing.manage')<a class="btn btn-plain" href="{{ route('tenant.prices.index') }}">{{ __('Set rates') }}</a>@endcan</div></x-empty></section>
    @endif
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
        </div>
    </div>
</x-layouts.panel>
