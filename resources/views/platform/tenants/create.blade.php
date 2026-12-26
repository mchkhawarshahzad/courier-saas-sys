<x-layouts.panel title="Add company">
    <x-page-head title="Add company" text="Creates and approves the company at once. The owner gets an email to choose a password." :back="route('platform.tenants.index')" back-label="Companies" />
    @if ($plans->isEmpty())
        <div class="panel"><x-empty icon="layers" title="Create a plan first"><p>Every company needs a plan that sets its limits and price.</p><a class="btn btn-primary" href="{{ route('platform.plans.create') }}">New plan</a></x-empty></div>
    @else
    <x-form :action="route('platform.tenants.store')">
        <div class="split even">
            <section class="panel"><div class="panel-head"><h2>Company</h2></div><div class="panel-body">
                <x-field name="company_name" label="Company name" data-slug-source />
                <x-field name="slug" label="Web address" :append="'.'.config('platform.central_domain')" autocomplete="off" hint="Lowercase letters, numbers and hyphens. It cannot be changed later." />
                <x-field name="country" label="Country" :options="$countries" placeholder-option="Choose a country" />
                <h3 class="mt-4 mb-3">Owner</h3>
                <x-field name="owner_name" label="Name" /><x-field name="email" type="email" label="Email" /><x-field name="phone" type="tel" label="Phone" optional />
            </div></section>
            <section class="panel"><div class="panel-head"><h2>Subscription</h2></div><div class="panel-body">
                <x-plan-terms :plans="$plans" />
                <x-switch name="trial" label="Start with the plan's free trial" :checked="true" hint="The price applies when the trial is over. Plans without trial days start as paid." />
            </div><div class="panel-foot"><button class="btn btn-primary" type="submit">Create company</button></div></section>
        </div>
    </x-form>
    @endif
</x-layouts.panel>
