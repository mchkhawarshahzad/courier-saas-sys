@php $taxes = old('taxes', $settings['tax_rates']) ?: []; $countries = \App\Core\Support\Regions::countries(); $bill = old('_scope') === 'billing'; @endphp
<x-layouts.panel title="Settings">
    <x-page-head title="Settings" text="Apply to the whole platform." />
    <x-form :action="route('platform.settings.update')" method="put"><div class="split even">
        <section class="panel"><div class="panel-head"><h2>Identity</h2></div><div class="panel-body"><x-field name="platform_name" label="Product name" :value="$settings['platform_name']" hint="Shown on the product site, in emails and as “Powered by”." /><x-field name="support_email" type="email" label="Support email" :value="$settings['support_email']" hint="Shown on the product site, used as the reply address, and told about new tickets." /></div></section>
        <section class="panel"><div class="panel-head"><h2>Sign-up</h2></div><div class="panel-body">
            <x-switch name="signups_open" label="Accept new sign-ups" :checked="$settings['signups_open']" />
            <x-switch name="auto_approve_signups" label="Approve sign-ups automatically" :checked="$settings['auto_approve_signups']" hint="Applies to plans with a free trial. Other sign-ups still wait for review." />
            <x-field name="default_grace_days" type="number" min="0" label="Grace days for new plans" :value="$settings['default_grace_days']" /></div></section>
    </div><button class="btn btn-primary mt-3" type="submit">Save settings</button></x-form>

    <h2 class="mt-5 mb-3">Security and privacy</h2>
    <x-form :action="route('platform.settings.security')" method="put" scope="security"><section class="panel"><div class="panel-body">
        <x-switch name="admins_two_factor" label="Every admin needs two-factor sign-in" :checked="$settings['admins_two_factor']" hint="Whoever has not set it up is asked to do so at the next page they open." />
        <x-field name="purge_after_days" type="number" min="7" max="3650" label="Keep the data of a closed company for so many days" :value="$settings['purge_after_days']" hint="After that an admin can delete it. Nothing is deleted without that." style="max-width: 9rem" /></div>
        <div class="panel-foot"><button class="btn btn-primary">Save</button></div></section></x-form>

    <h2 class="mt-5 mb-3">Your invoices</h2>
    <x-form :action="route('platform.settings.billing')" method="put" scope="billing"><div class="split even">
        <section class="panel"><div class="panel-head"><h2>Printed on them</h2></div><div class="panel-body"><x-field name="seller_name" label="Your legal name" :value="$settings['seller_name']" maxlength="160" /><x-field name="seller_address" type="textarea" label="Your address" :value="$settings['seller_address']" maxlength="500" optional /><x-field name="seller_tax_number" label="Your tax number" :value="$settings['seller_tax_number']" maxlength="60" optional />
            <x-field name="bank_details" type="textarea" label="Bank details" :value="$settings['bank_details']" maxlength="1000" optional hint="Companies see this on open invoices. Without it and without card payments they cannot know how to pay." /><x-field name="invoice_prefix" label="Numbers begin with" :value="$settings['invoice_prefix']" maxlength="20" /></div></section>
        <div class="stack"><section class="panel"><div class="panel-head"><h2>When they are due</h2></div><div class="panel-body"><x-field name="invoice_days_before" type="number" min="0" max="60" label="Write renewals so many days before the period ends" :value="$settings['invoice_days_before']" hint="They are due on the last day." /><x-field name="payment_terms_days" type="number" min="0" max="90" label="Days to pay everything else" :value="$settings['payment_terms_days']" /><x-field name="card_retry_days" label="Try a declined card again after days" :value="implode(', ', $settings['card_retry_days'])" optional hint="Each number counts from the try before." /></div></section>
        <section class="panel"><div class="panel-head"><h2>Tax by country</h2><button type="button" class="btn btn-sm btn-plain" data-price-add><i class="bi bi-plus-lg" aria-hidden="true"></i>Add country</button></div><div class="panel-body"><p class="soft">Added to prices, by the country on the billing details of the company. Countries without a row pay none.</p>
            <div data-price-rows>@foreach ($taxes as $i => $row)@include('platform._tax-row')@endforeach</div><template id="price-row">@include('platform._tax-row', ['i' => '__i__', 'row' => []])</template></div></section></div>
    </div><button class="btn btn-primary mt-3">Save billing settings</button></x-form>

    <section class="panel mt-5"><div class="panel-head"><h2>Card payments with Stripe</h2>@if ($stripe?->is_active)<x-tag :tone="$stripe->is_test ? 'warn' : 'good'">{{ $stripe->is_test ? 'Test mode' : 'On' }}</x-tag>@else<x-tag>Off</x-tag>@endif</div><div class="panel-body">
        @if (\App\Modules\Billing\Gateways\Stripe::UNTRIED)<div class="notice warn mb-3"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i><p>Written against Stripe’s published API, but not yet tried with a real account. Start with test keys, pay an invoice, let a saved card renew and refund once before you use live keys.</p></div>@endif
        <p>Card numbers are entered on Stripe’s own page and never pass through this system.</p>
        @if ($stripe)<dl class="facts"><dt>Account</dt><dd>{{ $stripe->account_name }}</dd><dt>Checked</dt><dd class="num">@time($stripe->checked_at)</dd></dl>@endif
        <x-form :action="route('platform.settings.stripe')" method="put" scope="stripe"><x-field name="secret_key" type="password" label="Secret key" autocomplete="off" :optional="(bool) $stripe" :hint="$stripe ? 'Leave empty to keep the one you saved.' : 'From the developer pages of your Stripe account.'" /><x-field name="webhook_secret" type="password" label="Signing secret of the webhook" autocomplete="off" :optional="(bool) $stripe" />
            <p>At Stripe, add a webhook to <span class="mono text-break">{{ route('central.hooks.stripe') }}</span> with the events payment_intent.succeeded, payment_intent.payment_failed, refund.created, refund.updated and refund.failed.</p><button class="btn btn-primary">{{ $stripe ? 'Save and check' : 'Connect' }}</button></x-form>
        @if ($stripe?->is_active)<form class="mt-3" method="post" action="{{ route('platform.settings.stripe.off') }}" data-confirm="Switch card payments off?" data-confirm-text="Companies pay by bank transfer until you connect again." data-confirm-button="Switch off">@csrf @method('delete')<button class="btn btn-bad">Switch off</button></form>@endif</div></section>
</x-layouts.panel>
