<x-layouts.panel :title="__('Promises')">
    <x-page-head :title="__('Promises')" :text="__('Parcels that should be delivered, or brought to the door for the first time, by a promised time.')" />
    @include('tenant.sla._tabs', ['tab' => 'index'])
    <section class="panel figures mb-3" aria-label="{{ __('What to show') }}">@foreach ($views as $k => $l)<div class="figure-cell"><a href="{{ route('tenant.sla.index', ['view' => $k]) }}" @if ($k === $view) aria-current="true" @endif><div class="label">{{ __($l) }}</div><div class="value num">{{ number_format($counts[$k]) }}</div></a></div>@endforeach</section>
    <section class="panel"><div class="panel-head"><h2>{{ __($views[$view]) }}</h2></div>
        @if ($rows->isEmpty())<x-empty icon="stopwatch" :title="__('No parcels here')"><p>{{ __('Parcels booked while a rule fits them appear here.') }}</p></x-empty>
        @else<table class="table table-stack"><thead><tr><th scope="col">{{ __('Parcel') }}</th><th scope="col">{{ __('To') }}</th><th scope="col">{{ __('Promise') }}</th><th scope="col">{{ __('Due') }}</th></tr></thead><tbody>@foreach ($rows as $p)<tr>
            <td><a class="main mono" href="{{ route('tenant.shipments.show', $p->shipment) }}">{{ $p->shipment->tracking_no }}</a><div class="soft small">{{ $p->shipment->merchant->business_name ?? $p->shipment->sender_name }}</div></td>
            <td data-label="{{ __('To') }}">{{ $p->shipment->receiver_name }}<div class="soft small">{{ $p->shipment->receiver_city }}@if ($p->shipment->destination) · {{ $p->shipment->destination->code }}@endif</div></td>
            <td data-label="{{ __('Promise') }}">{{ __($p->policy::KINDS[$p->kind]) }}<div class="soft small">{{ $p->policy->name }}, {{ __(':n hours', ['n' => $p->hours]) }}</div></td>
            <td data-label="{{ __('Due') }}" class="num">@time($p->due_at)<div class="small">@if ($p->state === 'missed'){{ __('done') }} @time($p->ended_at)@elseif ($p->due_at->isPast())<span class="text-bad">{{ __(':time late', ['time' => $p->due_at->diffForHumans(null, true)]) }}</span>@else{{ __(':time left', ['time' => $p->due_at->diffForHumans(null, true)]) }}@endif</div></td></tr>@endforeach</tbody></table>
            @if ($rows->hasPages())<div class="panel-foot">{{ $rows->links() }}</div>@endif @endif</section>
</x-layouts.panel>
