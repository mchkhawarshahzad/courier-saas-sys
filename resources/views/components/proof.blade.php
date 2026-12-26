{{-- A saved proof of delivery, with its files in the area of whoever looks. --}}
@props(['proof', 'shipment'])
@inject('area', 'App\Modules\Identity\Http\AuthArea')
@php $p = $proof; @endphp
<dl class="facts">
    <dt>{{ __('Handed to') }}</dt><dd>{{ $p->recipient }}@if ($p->relation && $p->relation !== 'self') ({{ __(\App\Modules\Dispatch\Models\ProofOfDelivery::RELATIONS[$p->relation]) }})@endif</dd>
    <dt>{{ __('When') }}</dt><dd>@time($p->delivered_at)</dd><dt>{{ __('Handed over by') }}</dt><dd>{{ $p->delivered_by }}</dd>
    @if ($p->pieces !== $p->pieces_total)<dt>{{ __('Pieces') }}</dt><dd class="num">{{ __(':n of :total', ['n' => $p->pieces, 'total' => $p->pieces_total]) }}</dd>@endif
    @unless ($p->money('amount_collected')->isZero())<dt>{{ __('Collected') }}</dt><dd class="num"><bdi>{{ $p->money('amount_collected') }}</bdi></dd>@endunless
    @if ($p->code_verified_at)<dt>{{ __('Delivery code') }}</dt><dd>{{ __('Checked') }}</dd>@endif
    @if ($p->latitude !== null)<dt>{{ __('Position') }}</dt><dd><a class="num" target="_blank" rel="noopener" href="https://www.openstreetmap.org/?mlat={{ $p->latitude }}&mlon={{ $p->longitude }}#map=17/{{ $p->latitude }}/{{ $p->longitude }}"><bdi dir="ltr">{{ round((float) $p->latitude, 5) }}, {{ round((float) $p->longitude, 5) }}</bdi></a></dd>@endif
    @if ($p->note)<dt>{{ __('Note') }}</dt><dd>{{ $p->note }}</dd>@endif
</dl>
@if ($p->signature_file_id || $p->photo_file_id)<div class="proof-files">@foreach (['signature' => 'Signature', 'photo' => 'Photo'] as $kind => $label)@if ($p->{$kind.'_file_id'})<a href="{{ $area->route('shipments.proofs.file', [$shipment, $p->ulid, $kind]) }}" target="_blank"><img src="{{ $area->route('shipments.proofs.file', [$shipment, $p->ulid, $kind]) }}" alt="{{ __($label) }}" loading="lazy"><span>{{ __($label) }}</span></a>@endif @endforeach</div>@endif
