@php $area = app(\App\Modules\Identity\Http\AuthArea::class); @endphp
<x-dynamic-component :component="$layout" :title="$t->subject" :index="false">
@unless ($own)<div class="container py-4">@endunless
    <x-page-head :title="$t->subject" :back="$own ? $area->route('support.index') : null" :back-label="__('Support')"><x-slot:meta><p class="d-flex flex-wrap gap-2 align-items-center"><span class="mono">{{ $t->number }}</span><x-tag :tone="$t::STATES[$t->state][1]">{{ $t->state === 'waiting' ? __('Waiting for you') : __($t::STATES[$t->state][0]) }}</x-tag>@if ($t->shipment)<span>{{ __('Shipment') }} @if ($own)<a class="mono" href="{{ $area->route('shipments.show', $t->shipment) }}">{{ $t->shipment->tracking_no }}</a>@else<span class="mono">{{ $t->shipment->tracking_no }}</span>@endif</span>@endif @if ($t->follows)<span>{{ __('Follows :number', ['number' => $t->follows->number]) }}</span>@endif</p></x-slot:meta></x-page-head>
    @if (! $own && session('status'))<div class="notice good mb-3" role="status"><p>{{ session('status') }}</p></div>@endif
    <div class="stack">
        @foreach ($t->claims as $c)<section class="panel"><div class="panel-body"><div class="d-flex flex-wrap gap-2 justify-content-between align-items-center"><div><strong>{{ __($c::KINDS[$c->kind]) }}</strong> <span class="mono soft">{{ $c->number }}</span></div><x-tag :tone="$c::STATES[$c->state][1]">{{ __($c::STATES[$c->state][0]) }}</x-tag></div>
            <dl class="facts mt-2 mb-0"><dt>{{ __('You asked for') }}</dt><dd class="num">{{ $c->money('claimed')->format() }}</dd>@if ($c->approved !== null)<dt>{{ __('Accepted') }}</dt><dd class="num">{{ $c->money('approved')->format() }}</dd>@endif @if ($c->note)<dt>{{ __('Our answer') }}</dt><dd>{{ $c->note }}</dd>@endif @if ($c->paid_at)<dt>{{ __('Paid') }}</dt><dd>@time($c->paid_at)@if ($c->merchant_id)<div class="soft small">{{ __('Added to your account. It pays open invoices first.') }}</div>@endif</dd>@endif</dl></div>
            @if ($own && $c->state === 'submitted')<div class="panel-foot"><x-form :action="$to('withdraw', $c)" :data-confirm="__('Withdraw this claim?')" :data-confirm-button="__('Withdraw')"><button class="btn btn-sm btn-plain">{{ __('Withdraw') }}</button></x-form></div>@endif</section>@endforeach
        @include('support._thread', ['staff' => false, 'file' => fn ($f) => $to('file', $f)])
        <section class="panel"><x-form :action="$to('write')" files><div class="panel-body">@if ($t->state === 'closed')<p>{{ __('This is closed. If you write again, we open a new ticket that leads back here.') }}</p>@endif
            <x-field name="body" type="textarea" label="Your message" rows="5" maxlength="8000" />@include('support._files')</div><div class="panel-foot"><button class="btn btn-primary">{{ __('Send') }}</button></div></x-form></section>
    </div>
@unless ($own)</div>@endunless
</x-dynamic-component>
