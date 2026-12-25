@php $pickup = $kind === 'pickup'; $title = ['pickup' => __('Request a pickup'), 'cancellation' => __('Ask to cancel :number', ['number' => $chosen->tracking_no ?? '']), 'return' => __('Ask for a return of :number', ['number' => $chosen->tracking_no ?? ''])][$kind]; $picked = old('shipments', $chosen ? [$chosen->ulid] : []); @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="$pickup ? route('tenant.portal.requests.index') : route('tenant.portal.shipments.show', $chosen)" :back-label="$pickup ? __('Requests') : $chosen->tracking_no" />
    @if (! $mayAsk)<section class="panel"><div class="panel-body">{{ __('Your merchant account is not active yet.') }}</div></section>
    @elseif ($pickup && $places->isEmpty())<section class="panel"><x-empty icon="shop" :title="__('Where do we collect?')"><p>{{ __('Save a store or pickup address first.') }}</p>@can('portal.addresses')<a class="btn btn-primary" href="{{ route('tenant.portal.places.create') }}">{{ __('Add an address') }}</a>@endcan</x-empty></section>
    @else<x-form :action="route('tenant.portal.requests.store', $kind)" style="max-width:860px"><section class="panel"><div class="panel-body">
        @if ($pickup)
            <x-field name="address" label="Collect from" :options="$places" />
            <div class="row g-3"><div class="col-sm-4"><x-field name="wanted_date" type="date" label="Day" :value="$today" min="{{ $today }}" /></div><div class="col-sm-4"><x-field name="wanted_window" label="Time" :options="array_combine(\App\Modules\Shipments\Models\Shipment::PICKUP_WINDOWS, \App\Modules\Shipments\Models\Shipment::PICKUP_WINDOWS)" placeholder-option="Any time" optional /></div><div class="col-sm-4"><x-field name="parcels" label="Number of parcels" type="number" min="1" hint="Not needed when you select shipments." optional /></div></div>
            @if ($waiting->isNotEmpty())<fieldset class="mb-3"><legend class="form-label">{{ __('Shipments to collect') }} <span class="optional">({{ __('optional') }})</span></legend><div class="pick-list">@foreach ($waiting as $s)<label class="form-check"><input class="form-check-input" type="checkbox" name="shipments[]" value="{{ $s->ulid }}" @checked(in_array($s->ulid, $picked, true))><span class="form-check-label"><span class="mono">{{ $s->tracking_no }}</span> {{ $s->receiver_name }}, {{ $s->receiver_city }}</span></label>@endforeach</div></fieldset>@endif
            <x-field name="reason" label="Note for the courier" maxlength="300" optional />
        @else<input type="hidden" name="shipments[]" value="{{ $chosen->ulid }}">
            <p>{{ $chosen->receiver_name }}, {{ $chosen->receiver_city }}</p><p>{{ $kind === 'return' ? __('If we accept, the parcel is not delivered and comes back to you. This can cost extra.') : __('We can cancel until the parcel leaves our branch.') }}</p>
            <x-field name="reason" type="textarea" label="Reason" maxlength="300" />@endif
        @error('shipments')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Send request') }}</button></div></section></x-form>@endif
</x-layouts.panel>
