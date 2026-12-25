<x-layouts.panel title="Settings">
    <x-page-head title="Settings" text="Apply to the whole platform." />
    <x-form :action="route('platform.settings.update')" method="put"><div class="split even">
        <section class="panel"><div class="panel-head"><h2>Identity</h2></div><div class="panel-body"><x-field name="platform_name" label="Product name" :value="$settings['platform_name']" hint="Shown on the product site, in emails and as “Powered by”." /><x-field name="support_email" type="email" label="Support email" :value="$settings['support_email']" hint="Shown on the product site and used as the reply address." /></div></section>
        <section class="panel"><div class="panel-head"><h2>Sign-up and billing</h2></div><div class="panel-body">
            <x-switch name="signups_open" label="Accept new sign-ups" :checked="$settings['signups_open']" />
            <x-switch name="auto_approve_signups" label="Approve sign-ups automatically" :checked="$settings['auto_approve_signups']" hint="Applies to plans with a free trial. Other sign-ups still wait for review." />
            <x-field name="default_grace_days" type="number" min="0" label="Grace days for new plans" :value="$settings['default_grace_days']" /></div></section>
    </div><button class="btn btn-primary mt-3" type="submit">Save settings</button></x-form>
</x-layouts.panel>
