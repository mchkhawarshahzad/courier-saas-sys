{{-- Everything that can be done at one stop. The same for riders and for staff who record on their behalf. --}}
@props(['stop', 'settings', 'operation', 'door' => false])
@inject('area', 'App\Modules\Identity\Http\AuthArea')
@php
    $s = $stop->shipment; $started = $stop->run->status === 'started'; $reasons = array_map(fn ($r) => __($r[0]), \App\Modules\Dispatch\Models\DeliveryAttempt::REASONS[$stop->kind]);
    $windows = \App\Modules\Shipments\Models\Shipment::PICKUP_WINDOWS; $ready = $stop->kind === 'pickup' ? $stop->isOpen() : $stop->status === 'loaded';
@endphp
@if (! $stop->isOpen())
    @php $last = $stop->attempts->last(); @endphp
    <section class="panel"><div class="panel-head"><h2>{{ __('Result') }}</h2><x-tag :tone="$stop::STATES[$stop->status][1]">{{ __($stop::STATES[$stop->status][0]) }}</x-tag></div><div class="panel-body">
        @if ($last?->proof)<x-proof :proof="$last->proof" :shipment="$s" />
        @else<dl class="facts">@if ($last?->reason)<dt>{{ __('Reason') }}</dt><dd>{{ __($last->reasonLabel()) }}</dd>@endif @if ($last?->parcels)<dt>{{ __('Parcels') }}</dt><dd class="num">{{ $last->parcels }}</dd>@endif @if ($last?->wanted_date)<dt>{{ __('Wanted on') }}</dt><dd class="num">{{ $last->wanted_date->translatedFormat('j M') }} {{ $last->wanted_window }}</dd>@endif @if ($last?->note ?? $stop->note)<dt>{{ __('Note') }}</dt><dd>{{ $last->note ?? $stop->note }}</dd>@endif<dt>{{ __('When') }}</dt><dd>@time($stop->closed_at)</dd></dl>@endif</div></section>
@elseif (! $started)<div class="notice"><i class="bi bi-info-circle" aria-hidden="true"></i><p>{{ __('Results can be saved once the run has started.') }}</p></div>
@elseif (! $ready)<div class="notice warn"><i class="bi bi-upc-scan" aria-hidden="true"></i><p>{{ __('Scan this parcel onto the run first.') }}</p></div>
@else
    @if ($stop->kind === 'pickup')
        @if ($s)<section class="panel"><div class="panel-head"><h2>{{ __('Collect the parcel') }}</h2></div><div class="panel-body"><x-scan :action="$area->route('stops.collect', $stop)" button="Collected" data-back="{{ $area->route('runs.show', $stop->run) }}"><input type="hidden" name="latitude" data-latitude><input type="hidden" name="longitude" data-longitude></x-scan>
            <ul class="log mx-n3" data-part="pieces">@foreach ($s->pieces as $p)<li><span class="mono">{{ $p->barcode }}</span>@if ($p->holder_type === 'sender')<span class="soft">{{ __('To scan') }}</span>@else<x-tag tone="good">{{ __('Collected') }}</x-tag>@endif</li>@endforeach</ul></div></section>
        @else<section class="panel"><div class="panel-head"><h2>{{ __('Collect the parcels') }}</h2></div><x-form :action="$area->route('stops.collect-unbooked', $stop)" scope="unbooked"><div class="panel-body"><p class="soft">{{ __('These parcels are not booked yet. Count them; the branch books them when you arrive.') }}</p><input type="hidden" name="operation_id" value="{{ $operation }}"><input type="hidden" name="latitude" data-latitude><input type="hidden" name="longitude" data-longitude>
            <x-field name="parcels" type="number" min="1" max="1000" label="Number of parcels" :value="$stop->request?->parcels" /><x-field name="note" label="Note" maxlength="500" optional /></div><div class="panel-foot"><button class="btn btn-primary">{{ __('Save pickup') }}</button></div></x-form></section>
            <section class="panel"><div class="panel-head"><h2>{{ __('Parcels with a label') }}</h2></div><div class="panel-body"><x-scan :action="$area->route('stops.collect', $stop)" button="Collected"><input type="hidden" name="latitude" data-latitude><input type="hidden" name="longitude" data-longitude></x-scan></div></section>@endif
    @else<section class="panel"><div class="panel-head"><h2>{{ $stop->kind === 'return' ? __('Hand back to the sender') : __('Hand over') }}</h2>
            @if ($settings->needs_code && $stop->kind === 'delivery')<form method="post" action="{{ $area->route('stops.code', $stop) }}">@csrf<button class="btn btn-sm btn-plain">{{ __('Send a new code') }}</button></form>@endif</div>
        <x-form :action="$area->route('stops.deliver', $stop)" files scope="deliver" data-position><div class="panel-body"><x-hand-over :shipment="$s" :settings="$settings" :operation="$operation" :back="$stop->kind === 'return'" :door="$door" /></div>
            <div class="panel-foot"><button class="btn btn-primary btn-lg w-100">{{ $stop->kind === 'return' ? __('Save return') : __('Save delivery') }}</button></div></x-form></section>@endif
    <section class="panel"><details @if (old('_scope') === 'fail') open @endif><summary class="panel-head"><h2>{{ $stop->kind === 'pickup' ? __('Pickup not possible') : __('Not handed over') }}</h2><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
        <x-form :action="$area->route('stops.fail', $stop)" scope="fail" data-position><div class="panel-body"><input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="latitude" data-latitude><input type="hidden" name="longitude" data-longitude>
            <x-field name="reason" label="Reason" :options="$reasons" placeholder-option="Choose" data-shows="wanted" data-shows-for="other_day" />
            @if ($stop->kind === 'delivery')<div class="row g-3" data-shown="wanted"><div class="col-sm-6"><x-field name="wanted_date" type="date" label="Day the receiver wants" :min="now(\App\Core\Support\LocalTime::timezone())->toDateString()" optional /></div><div class="col-sm-6"><x-field name="wanted_window" label="Time" :options="array_combine($windows, $windows)" placeholder-option="Any time" optional /></div></div>@endif
            <x-field name="note" label="Note" maxlength="300" optional /></div><div class="panel-foot"><button class="btn btn-bad">{{ __('Save') }}</button></div></x-form></details></section>
@endif
