<x-layouts.panel title="Dashboard">
    <x-page-head title="Dashboard"><a class="btn btn-primary" href="{{ route('platform.tenants.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add company</a></x-page-head>
    <div class="stack">
        <div class="panel figures">
            @foreach ([['Active companies', $counts['active'] ?? 0, ['status' => 'active']], ['On trial', $trials, ['subscription' => 'trialing', 'status' => 'active']], ['Awaiting approval', $counts['pending'] ?? 0, ['status' => 'pending']], ['Suspended', $counts['suspended'] ?? 0, ['status' => 'suspended']], ['Closed', $counts['terminated'] ?? 0, ['status' => 'terminated']]] as [$label, $value, $query])
                <div class="figure-cell"><a href="{{ route('platform.tenants.index', $query) }}"><div class="label">{{ $label }}</div><div class="value num">{{ number_format($value) }}</div></a></div>
            @endforeach
        </div>
        <div class="split even">
            <section class="panel">
                <div class="panel-head"><h2>Recurring revenue</h2>
                    @if (count($revenue) > 1)
                        <form method="get"><label class="visually-hidden" for="currency">Currency</label><select class="form-select form-select-sm" id="currency" name="currency" data-autosubmit>@foreach ($revenue as $code => $row)<option @selected($code === $currency)>{{ $code }}</option>@endforeach</select></form>
                    @endif</div>
                @if (! $currency)
                    <x-empty icon="graph-up" title="No paying companies yet"><p>Revenue appears when a paid subscription becomes active. Trials are not counted.</p></x-empty>
                @else
                    <div class="panel-body">
                        <div class="d-flex flex-wrap gap-4 mb-4">
                            <div class="figure-cell p-0 border-0"><div class="label">Per month (MRR)</div><div class="value num">{{ $revenue[$currency]['mrr'] }}</div></div>
                            <div class="figure-cell p-0 border-0"><div class="label">Per year (ARR)</div><div class="value num">{{ $revenue[$currency]['arr'] }}</div></div>
                        </div>
                        <h3>Monthly revenue by plan</h3>
                        @php $top = max(array_map(fn ($p) => (float) $p['mrr']->amount(), $byPlan)); @endphp
                        <dl class="bars mt-3">
                            @foreach ($byPlan as $row)
                                <dt class="fw-normal">{{ $row['plan'] }}</dt>
                                <dd class="track m-0" tabindex="0" data-tip="{{ $row['plan'] }}: {{ $row['mrr'] }} from {{ $row['subscriptions'] }} {{ Str::plural('company', $row['subscriptions']) }}"><span class="bar" style="width:{{ round((float) $row['mrr']->amount() / $top * 62, 1) }}%"></span><span class="val num">{{ $row['mrr'] }}</span></dd>
                            @endforeach
                        </dl>
                        @if (count($revenue) > 1)<p class="soft small mt-3 mb-0">Currencies are shown separately and never added together.</p>@endif
                    </div>
                @endif
            </section>
            <section class="panel"><div class="panel-head"><h2>New companies per week</h2></div><div class="panel-body"><x-column-chart :data="$signups" unit="New companies" period="Week of" /></div></section>
        </div>
        <div class="split even">
            <div class="stack">
                <section class="panel"><div class="panel-head"><h2>Waiting for approval</h2></div>
                    @forelse ($pending as $t)
                        @if ($loop->first)<ul class="log">@endif
                        <li><div><a class="fw-medium" href="{{ route('platform.tenants.show', $t) }}">{{ $t->name }}</a><div class="soft small">{{ $t->email }}@if ($t->requestedPlan) · {{ $t->requestedPlan->name }}@endif</div></div><span class="soft small">{{ $t->created_at->diffForHumans() }}</span></li>
                        @if ($loop->last)</ul>@endif
                    @empty<x-empty icon="check2-circle" title="Nothing waiting"><p>New sign-ups will show here.</p></x-empty>@endforelse
                </section>
                <section class="panel"><div class="panel-head"><h2>Ending within 7 days</h2></div>
                    @forelse ($ending as $s)
                        @if ($loop->first)<ul class="log">@endif
                        <li><div><a class="fw-medium" href="{{ route('platform.tenants.show', $s->tenant) }}">{{ $s->tenant->name }}</a><div class="soft small">{{ $s->plan->name }} · {{ $s->price() }}</div></div><div class="text-end"><x-tag :tone="$s->status->tone()">{{ $s->status->label() }}</x-tag><div class="soft small">@time($s->deadline(), 'j M Y')</div></div></li>
                        @if ($loop->last)</ul>@endif
                    @empty<x-empty icon="calendar-check" title="No renewals due"><p>Trials and periods that end soon will show here.</p></x-empty>@endforelse
                </section>
            </div>
            <section class="panel"><div class="panel-head"><h2>Recent activity</h2><a href="{{ route('platform.audit') }}">Audit log</a></div><x-activity :logs="$activity" company /></section>
        </div>
    </div>
</x-layouts.panel>
