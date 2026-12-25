<x-layouts.panel title="Audit log">
    <x-page-head title="Audit log" text="Every change on the platform and in every company." />
    <x-audit-table :logs="$logs" :filters="$filters" :areas="$areas" :timezone="$timezone" :action="route('platform.audit')" platform />
</x-layouts.panel>
