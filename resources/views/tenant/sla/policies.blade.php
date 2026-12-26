@php $may = auth()->user()->hasPermission('operations.manage'); $P = \App\Modules\Sla\Models\SlaPolicy::class; @endphp
<x-layouts.panel :title="__('Rules for promises')">
    <x-page-head :title="__('Promises')" :text="__('The rule that names a parcel most exactly counts. A parcel keeps the promise it was booked with.')">@if ($may)<a class="btn btn-primary" href="{{ route('tenant.sla.create') }}">{{ __('Add a rule') }}</a>@endif</x-page-head>
    @include('tenant.sla._tabs', ['tab' => 'policies'])
    <section class="panel">@if ($policies->isEmpty())<x-empty icon="stopwatch" :title="__('No rules yet')"><p>{{ __('Say how soon parcels must arrive, for everyone or for one service, merchant or country.') }}</p></x-empty>
        @else<table class="table table-stack"><thead><tr><th scope="col">{{ __('Rule') }}</th><th scope="col">{{ __('For') }}</th><th scope="col">{{ __('Clock') }}</th><th scope="col" class="end">{{ __('Hours') }}</th></tr></thead><tbody>@foreach ($policies as $p)<tr>
            <td>@if ($may)<a class="main" href="{{ route('tenant.sla.edit', $p) }}">{{ $p->name }}</a>@else<span class="main">{{ $p->name }}</span>@endif @unless ($p->is_active)<x-tag tone="mute">{{ __('Off') }}</x-tag>@endunless<div class="soft small">{{ __($P::KINDS[$p->kind]) }}</div></td>
            <td data-label="{{ __('For') }}">{{ implode(', ', array_filter([$p->merchant?->business_name, $p->service?->name, $p->from_country ? __('from :country', ['country' => \App\Core\Support\Regions::countries()[$p->from_country]]) : null, $p->to_country ? __('to :country', ['country' => \App\Core\Support\Regions::countries()[$p->to_country]]) : null])) ?: __('Every parcel') }}</td>
            <td data-label="{{ __('Clock') }}">{{ __($P::STARTS[$p->starts]) }}<div class="soft small">{{ implode(', ', array_filter([$p->skip_holds ? __('stops on hold') : null, $p->skip_closed_days ? __('not on closed days') : null])) }}</div></td>
            <td class="end num" data-label="{{ __('Hours') }}">{{ $p->hours }}</td></tr>@endforeach</tbody></table>@endif</section>
</x-layouts.panel>
