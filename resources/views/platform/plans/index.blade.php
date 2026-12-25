<x-layouts.panel title="Plans">
    <x-page-head title="Plans" text="Editing a plan changes limits for everyone on it. Existing customers keep the price they agreed."><a class="btn btn-primary" href="{{ route('platform.plans.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>New plan</a></x-page-head>
    <div class="panel">
        @if ($plans->isEmpty())<x-empty icon="layers" title="No plans yet"><p>A plan sets price and limits. Companies cannot sign up until one exists.</p><a class="btn btn-primary" href="{{ route('platform.plans.create') }}">New plan</a></x-empty>
        @else<table class="table table-stack"><thead><tr><th scope="col">Plan</th><th scope="col">Prices</th><th scope="col">Limits enforced now</th><th scope="col" class="end">Companies</th><th scope="col">Visibility</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
            @foreach ($plans as $plan)<tr><td><a class="main" href="{{ route('platform.plans.edit', $plan) }}">{{ $plan->name }}</a><div class="soft small">{{ $plan->trial_days }} trial days · {{ $plan->grace_days }} grace days</div></td>
                <td data-label="Prices" class="num"><span>@foreach ($plan->prices as $price)<span class="d-block text-nowrap">{{ $price->money() }} / {{ $price->billing_interval->per() }}</span>@endforeach</span></td>
                <td data-label="Limits"><span>{{ $plan->describeFeature('staff_users') }} staff · {{ $plan->describeFeature('storage_mb') }} storage{{ $plan->featureValue('white_label') ? ' · white label' : '' }}</span></td>
                <td data-label="Companies" class="end num">{{ $plan->live_count }}</td>
                <td data-label="Visibility">@if (! $plan->is_active)<x-tag>Off</x-tag>@elseif ($plan->is_public)<x-tag tone="good">Public</x-tag>@else<x-tag tone="info">Hidden</x-tag>@endif</td>
                <td class="end"><a class="btn btn-sm btn-plain" href="{{ route('platform.plans.edit', $plan) }}">Edit<span class="visually-hidden"> {{ $plan->name }}</span></a></td></tr>@endforeach
        </tbody></table>@endif
    </div>
</x-layouts.panel>
