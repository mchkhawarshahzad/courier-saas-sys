<x-layouts.website :title="__('Emails about parcels')" :index="false"><div class="w-title"><div class="wrap"><h1>{{ __('Emails about parcels') }}</h1></div></div><div class="w-tool"><div class="wrap">
    @if (request()->boolean('done'))<p>{{ __('Done. You get no more emails about parcels from us. A code that you need to receive a parcel is still sent.') }}</p>
    @else<p>{{ __('Stop all emails about parcels to :address?', ['address' => $message->recipient]) }}</p><form method="post"><button class="btn btn-primary">{{ __('Stop these emails') }}</button></form>@endif
</div></div></x-layouts.website>
