<x-layouts.panel :title="__('Prices')">
    <x-page-head :title="__('Prices')" :text="__('What customers pay. A merchant’s own contract comes first, then the company’s list.')">@can('pricing.manage')<button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#new-list"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('New price list') }}</button>@endcan</x-page-head>
    @include('tenant.prices._tabs', ['tab' => 'index'])
    <section class="panel">@if ($cards->isEmpty())<x-empty icon="tags" :title="__('No price lists yet')"><p>{{ __('Until one is published, a freight price must be typed at each booking.') }}</p></x-empty>
        @else<table class="table table-hover table-stack fit"><thead><tr><th scope="col">{{ __('Price list') }}</th><th scope="col">{{ __('For') }}</th><th scope="col">{{ __('Currency') }}</th><th scope="col">{{ __('In use') }}</th><th scope="col">{{ __('Next') }}</th></tr></thead><tbody>
            @foreach ($cards as $c)@php $now = $c->current(); $next = $c->versions->first(fn ($v) => $v->state() === 'scheduled'); @endphp<tr><td><a class="main" href="{{ route('tenant.prices.show', $c) }}">{{ $c->name }}</a>@unless ($c->is_active) <x-tag>{{ __('Not in use') }}</x-tag>@endunless</td>
                <td data-label="{{ __('For') }}">{{ $c->merchant?->business_name ?? __('Everyone') }}</td><td data-label="{{ __('Currency') }}">{{ $c->currency }}</td>
                <td data-label="{{ __('In use') }}">@if ($now)<x-tag tone="good">{{ __('Version :n', ['n' => $now->version]) }}</x-tag>@else<x-tag tone="warn">{{ __('Nothing published') }}</x-tag>@endif</td>
                <td data-label="{{ __('Next') }}">@if ($next){{ __('Version :n from :day', ['n' => $next->version, 'day' => $next->effective_from->isoFormat('LL')]) }}@elseif ($c->draft()){{ __('Draft') }}@else<span class="soft">–</span>@endif</td></tr>@endforeach</tbody></table>{{ $cards->links() }}@endif</section>
    @can('pricing.manage')<x-modal id="new-list" :title="__('New price list')"><x-form :action="route('tenant.prices.store')" scope="new-list">
        <x-field name="name" label="Name" maxlength="80" />
        <x-field name="merchant" label="For" :options="$merchants->mapWithKeys(fn ($m) => [$m->ulid => $m->business_name])" placeholder-option="Everyone without a contract" optional />
        <x-field name="currency" label="Currency" :options="array_combine($currencies, $currencies)" hint="Currencies with an exchange rate appear here." />
        <x-field name="copy" label="Start with the prices of" :options="$cards->mapWithKeys(fn ($c) => [$c->ulid => $c->name.' · '.$c->currency])" placeholder-option="Nothing, start empty" optional />
        <button class="btn btn-primary">{{ __('Create price list') }}</button></x-form></x-modal>@endcan
</x-layouts.panel>
