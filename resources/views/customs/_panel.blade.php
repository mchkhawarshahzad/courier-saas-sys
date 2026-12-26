{{-- On the page of a shipment to another country, in every area. --}}
@inject('area', 'App\Modules\Identity\Http\AuthArea')
@if (\App\Modules\Customs\Customs::needed($s))
    @php
        $customs = app(\App\Modules\Customs\Customs::class);
        try { $missing = $customs->missing($s); } catch (\App\Core\Exceptions\DomainRuleViolation $e) { $missing = [$e->getMessage()]; }
        $waits = $missing !== [] && ! $s->isClosed() && ! $customs->hasLeft($s);
    @endphp
    <section class="panel"><div class="panel-head"><h2>{{ __('Customs') }}</h2><a href="{{ $area->route('shipments.customs.show', $s) }}">{{ $waits ? __('Complete it') : __('Open') }}</a></div><div class="panel-body">@if ($waits)<x-tag tone="warn">{{ __('Cannot leave yet') }}</x-tag><p class="mt-2 mb-0">{{ __('Missing: :what.', ['what' => implode(', ', $missing)]) }}</p>@elseif ($missing)<span class="soft">{{ __('There is no declaration.') }}</span>@else<x-tag tone="good">{{ __('Complete') }}</x-tag>@endif</div></section>
@endif
