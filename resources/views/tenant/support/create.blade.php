@php $T = \App\Modules\Support\Models\Ticket::class; @endphp
<x-layouts.panel :title="__('New ticket')">
    <x-page-head :title="__('New ticket')" :text="__('For somebody who called or came by. It starts with you.')" :back="route('tenant.support.index')" :back-label="__('Tickets')" />
    <x-form :action="route('tenant.support.store')" files><section class="panel"><div class="panel-body">
        <x-field name="tracking_no" label="Tracking number" :value="$number" maxlength="40" hint="For a merchant’s shipment, leave the name empty: the merchant sees the ticket in the portal." optional />
        <div class="row"><div class="col-sm-4"><x-field name="name" label="Name" maxlength="160" optional /></div><div class="col-sm-4"><x-field name="email" type="email" label="Email" hint="Gets a link to read and answer." optional /></div><div class="col-sm-4"><x-field name="phone" type="tel" label="Phone" optional /></div>
            <div class="col-sm-6"><x-field name="topic" label="About" :options="array_map(__(...), $T::TOPICS)" /></div><div class="col-sm-6"><x-field name="priority" label="Priority" :options="array_map(fn ($p) => __($p[0]), $T::PRIORITIES)" value="normal" /></div></div>
        <x-field name="subject" label="Subject" maxlength="160" /><x-field name="body" type="textarea" label="What they told you" rows="5" maxlength="8000" hint="The person can read this." />@include('support._files')
    </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Open ticket') }}</button></div></section></x-form>
</x-layouts.panel>
