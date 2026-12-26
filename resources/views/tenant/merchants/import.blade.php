<x-layouts.panel :title="__('Import merchants and customers')">
    <x-page-head :title="__('Import merchants and customers')" :text="__('Bring them over from the system you used before.')" :back="route('tenant.merchants.index')" :back-label="__('Merchants')" />
    @include('tenant.merchants._import')
</x-layouts.panel>
