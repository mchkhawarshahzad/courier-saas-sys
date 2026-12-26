<x-layouts.panel title="Companies">
    <x-page-head title="Companies" :text="$tenants->total().' '.Str::plural('company', $tenants->total())"><a class="btn btn-primary" href="{{ route('platform.tenants.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add company</a></x-page-head>
    <div class="panel">
        <form class="filters" method="get">
            <div class="grow"><label class="form-label" for="q">Search</label><input class="form-control" type="search" id="q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Name, address or email"></div>
            <div><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><option value="">Any</option>@foreach (\App\Tenancy\Enums\TenantStatus::cases() as $s)<option value="{{ $s->value }}" @selected(($filters['status'] ?? '') === $s->value)>{{ $s->label() }}</option>@endforeach</select></div>
            <div><label class="form-label" for="subscription">Subscription</label><select class="form-select" id="subscription" name="subscription"><option value="">Any</option>@foreach (\App\Modules\Billing\Enums\SubscriptionStatus::cases() as $s)<option value="{{ $s->value }}" @selected(($filters['subscription'] ?? '') === $s->value)>{{ $s->label() }}</option>@endforeach</select></div>
            <div><label class="form-label" for="plan">Plan</label><select class="form-select" id="plan" name="plan"><option value="">Any</option>@foreach ($plans as $p)<option value="{{ $p->ulid }}" @selected(($filters['plan'] ?? '') === $p->ulid)>{{ $p->name }}</option>@endforeach</select></div>
            <div class="d-flex gap-2"><button class="btn btn-plain">Apply</button>@if (array_filter($filters))<a class="btn" href="{{ route('platform.tenants.index') }}">Clear</a>@endif</div>
        </form>
        @if ($tenants->isEmpty())
            <x-empty icon="buildings" title="No companies found"><p>{{ array_filter($filters) ? 'No company matches these filters.' : 'Companies appear here when they sign up or when you add one.' }}</p></x-empty>
        @else
            <table class="table table-hover table-stack">
                <thead><tr><th scope="col">Company</th><th scope="col">Status</th><th scope="col">Plan</th><th scope="col">Subscription</th><th scope="col" class="end">Staff</th><th scope="col">Joined</th></tr></thead>
                <tbody>@foreach ($tenants as $t)
                    <tr><td><a class="main" href="{{ route('platform.tenants.show', $t) }}">{{ $t->name }}</a><div class="soft small mono">{{ $t->slug }}</div></td>
                        <td data-label="Status"><x-tag :tone="$t->status->tone()">{{ $t->status->label() }}</x-tag></td>
                        <td data-label="Plan">@if ($t->subscription)<span>{{ $t->subscription->plan->name }}<span class="soft small d-block num">{{ $t->subscription->price() }} / {{ $t->subscription->billing_interval->per() }}</span></span>@elseif ($t->requestedPlan)<span class="soft">Asked for {{ $t->requestedPlan->name }}</span>@else – @endif</td>
                        <td data-label="Subscription">@if ($t->subscription)<x-tag :tone="$t->subscription->status->tone()">{{ $t->subscription->status->label() }}</x-tag>@else – @endif</td>
                        <td data-label="Staff" class="end num">{{ $t->staff_count }}</td>
                        <td data-label="Joined" class="num">@time($t->created_at, 'j M Y')</td></tr>
                @endforeach</tbody>
            </table>
            @if ($tenants->hasPages())<div class="panel-foot">{{ $tenants->links() }}</div>@endif
        @endif
    </div>
</x-layouts.panel>
