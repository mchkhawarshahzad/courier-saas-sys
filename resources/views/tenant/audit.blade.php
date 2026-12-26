<x-layouts.panel :title="__('Audit log')">
    <x-page-head :title="__('Audit log')" :text="__('Who changed what, including platform support. Entries cannot be edited or deleted.')" />
    <x-audit-table :logs="$logs" :filters="$filters" :areas="$areas" :timezone="$timezone" :action="route('tenant.audit')" />
</x-layouts.panel>
