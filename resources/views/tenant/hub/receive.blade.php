<x-layouts.panel :title="__('Scan in')">
    <x-page-head :title="__('Scan in')" :text="__('For parcels that arrive without a manifest: brought by a rider, handed in, or taken out of a bag.')" />
    <div class="split even">
        <section class="panel"><div class="panel-body">@if ($branches->isEmpty())<p class="m-0">{{ __('You are not assigned to a branch yet.') }}</p>@else
            <x-scan :action="route('tenant.hub.receive')" button="Receive" data-log="scanned"><div class="mt-3"><x-field name="branch" label="Branch" :options="$branches->mapWithKeys(fn ($b) => [$b->ulid => $b->title()])" :value="$branch?->ulid" /></div></x-scan>@endif</div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Scanned just now') }}</h2></div><ul class="log" id="scanned"><li class="soft" data-empty>{{ __('Nothing yet.') }}</li></ul></section>
    </div>
</x-layouts.panel>
