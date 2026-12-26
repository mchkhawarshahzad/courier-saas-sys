@php $area = app(\App\Modules\Identity\Http\AuthArea::class); $layout = $area->layout(); $claim = \App\Modules\Support\Models\Claim::class; @endphp
<x-dynamic-component :component="$layout" :title="__('Write to us')">
    <x-page-head :title="__('Write to us')" :back="$area->route('support.index')" :back-label="__('Support')" />
    <x-form :action="$area->route('support.store')" files><section class="panel"><div class="panel-body">
        <div class="row"><div class="col-sm-6"><x-field name="topic" label="What is it about?" :options="array_map(__(...), \App\Modules\Support\Models\Ticket::TOPICS)" :value="$shipment ? 'shipment' : 'other'" /></div><div class="col-sm-6"><x-field name="tracking_no" label="Tracking number" :value="$shipment?->tracking_no" maxlength="40" optional /></div></div>
        <x-field name="subject" label="Subject" maxlength="160" /><x-field name="body" type="textarea" label="Message" rows="6" maxlength="8000" />
        <x-field name="kind" label="Ask for compensation" :options="array_map(__(...), $claim::KINDS)" placeholder-option="No" data-shows="claim" :data-shows-for="implode(' ', array_keys($claim::KINDS))" optional />
        <div data-shown="claim"><x-field name="amount" label="Amount you ask for" inputmode="decimal" :append="$shipment?->currency" hint="In the currency of the shipment. Add photos or an invoice, so that we can decide sooner." /></div>
        @include('support._files')
    </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Send') }}</button></div></section></x-form>
</x-dynamic-component>
