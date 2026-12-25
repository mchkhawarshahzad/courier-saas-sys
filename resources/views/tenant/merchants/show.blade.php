@php use App\Modules\Merchants\Enums\MerchantStatus as S; $words = ['active' => $merchant->status === S::Suspended ? 'Restore' : 'Approve', 'rejected' => 'Reject', 'suspended' => 'Suspend']; @endphp
<x-layouts.panel :title="$merchant->business_name">
    <x-page-head :title="$merchant->business_name" :back="route('tenant.merchants.index')" :back-label="__('Merchants')">
        <x-slot:meta><p><span class="mono">{{ $merchant->code }}</span> <x-tag :tone="$merchant->status->tone()">{{ __($merchant->status->label()) }}</x-tag></p></x-slot:meta>
        @if ($merchant->status === S::Active)@can('shipments.view')<a class="btn btn-plain" href="{{ route('tenant.shipments.index', ['merchant' => $merchant->ulid]) }}">{{ __('Shipments') }}</a>@endcan @endif
        @can('merchants.manage')<a class="btn btn-plain" href="{{ route('tenant.merchants.edit', $merchant) }}">{{ __('Edit') }}</a>@endcan
        @can('merchants.approve')@foreach ($merchant->status->next() as $to)
            @if ($to === S::Active)<form method="post" action="{{ route('tenant.merchants.decide', $merchant) }}">@csrf @method('put')<input type="hidden" name="status" value="active"><button class="btn btn-primary">{{ __($words['active']) }}</button></form>
            @else<button type="button" class="btn btn-bad" data-bs-toggle="modal" data-bs-target="#decide">{{ __($words[$to->value]) }}</button>@endif
        @endforeach @endcan
    </x-page-head>
    @if ($merchant->status_reason)<div class="notice {{ $merchant->status === S::Active ? '' : 'warn' }} mb-3"><i class="bi bi-chat-left-text" aria-hidden="true"></i><p>{{ $merchant->status_reason }}</p></div>@endif
    <div class="split">
        <section class="panel"><div class="panel-head"><h2>{{ __('Latest shipments') }}</h2></div>
            @if ($shipments === null)<div class="panel-body soft">{{ __('Your role does not include viewing shipments.') }}</div>
            @elseif ($shipments->isEmpty())<x-empty icon="box-seam" :title="__('No shipments yet')" />
            @else<table class="table table-hover table-stack fit"><thead><tr><th scope="col">{{ __('Shipment') }}</th><th scope="col">{{ __('To') }}</th><th scope="col">{{ __('Status') }}</th></tr></thead><tbody>@foreach ($shipments as $s)<tr><td><a class="main mono" href="{{ route('tenant.shipments.show', $s) }}">{{ $s->tracking_no }}</a><div class="soft small">@time($s->created_at)</div></td><td data-label="{{ __('To') }}">{{ $s->receiver_name }}, {{ $s->receiver_city }}</td><td data-label="{{ __('Status') }}"><x-status :shipment="$s" :statuses="app(\App\Modules\Shipments\StatusMachine::class)->statuses()" /></td></tr>@endforeach</tbody></table>@endif</section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Details') }}</h2></div><div class="panel-body"><dl class="facts">
            <dt>{{ __('Contact') }}</dt><dd>{{ $merchant->contact_name }}</dd><dt>{{ __('Phone') }}</dt><dd>{{ $merchant->phone }}</dd><dt>{{ __('Email') }}</dt><dd>{{ $merchant->email ?? '–' }}</dd><dt>{{ __('Tax number') }}</dt><dd>{{ $merchant->tax_number ?? '–' }}</dd>
            <dt>{{ __('Payment') }}</dt><dd>{{ __(\App\Modules\Merchants\Models\Merchant::BILLING[$merchant->billing_type]) }}</dd><dt>{{ __('Home branch') }}</dt><dd>{{ $merchant->branch->name ?? __('All branches') }}</dd>
            <dt>{{ __('Address') }}</dt><dd>{{ $merchant->line1 }}@if ($merchant->line2)<br>{{ $merchant->line2 }}@endif<br>{{ implode(', ', array_filter([$merchant->city, $merchant->state, $merchant->postal_code])) }}</dd>
            @if ($merchant->decided_at)<dt>{{ __('Last decision') }}</dt><dd>@time($merchant->decided_at) {{ __('by :name', ['name' => $merchant->decidedBy->name ?? '–']) }}</dd>@endif
            @if ($merchant->notes)<dt>{{ __('Notes') }}</dt><dd style="white-space:pre-line">{{ $merchant->notes }}</dd>@endif
        </dl></div></section>
    </div>
    @can('merchants.approve')@foreach (array_filter($merchant->status->next(), fn ($s) => $s !== S::Active) as $to)
        <x-modal id="decide" :title="__($words[$to->value].' this merchant')"><x-form :action="route('tenant.merchants.decide', $merchant)" method="put" scope="decide"><input type="hidden" name="status" value="{{ $to->value }}"><p>{{ __('The merchant can no longer book. Shipments on their way continue.') }}</p><x-field name="reason" type="textarea" label="Reason" /><button class="btn btn-bad">{{ __($words[$to->value]) }}</button></x-form></x-modal>
    @endforeach @endcan
</x-layouts.panel>
