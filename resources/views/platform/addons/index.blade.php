@php $T = \App\Modules\Billing\Models\AddonPrice::TYPES; @endphp
<x-layouts.panel title="Add-ons">
    <x-page-head title="Add-ons" text="What companies can buy beside their plan. A plan can also contain them."><a class="btn btn-primary" href="{{ route('platform.addons.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>New add-on</a></x-page-head>
    <div class="panel">@if ($addons->isEmpty())<x-empty icon="puzzle" title="No add-ons yet"><p>Sell shipment credits, higher limits, carrier connectors or services.</p><a class="btn btn-primary" href="{{ route('platform.addons.create') }}">New add-on</a></x-empty>
        @else<table class="table table-stack"><thead><tr><th scope="col">Add-on</th><th scope="col">Gives</th><th scope="col">Prices</th><th scope="col" class="end">Companies</th><th scope="col">Visibility</th></tr></thead><tbody>
            @foreach ($addons as $a)<tr><td><a class="main" href="{{ route('platform.addons.edit', $a) }}">{{ $a->name }}</a><div class="soft small">{{ $a::KINDS[$a->kind][0] }}</div></td><td data-label="Gives">{{ $a->gives() }}</td>
                <td data-label="Prices" class="num"><span>@forelse ($a->prices as $p)<span class="d-block text-nowrap">{{ $p->money() }} {{ strtolower($T[$p->price_type]) }}</span>@empty<span class="soft">Only in plans or for free</span>@endforelse</span></td>
                <td data-label="Companies" class="end num">{{ $a->active_count }}</td><td data-label="Visibility">@if (! $a->is_active)<x-tag>Off</x-tag>@elseif ($a->is_public)<x-tag tone="good">Public</x-tag>@else<x-tag tone="info">Hidden</x-tag>@endif</td></tr>@endforeach</tbody></table>@endif</div>
</x-layouts.panel>
