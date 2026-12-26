@php
    $domain = config('platform.central_domain');
    $currency = $plans->flatMap->prices->pluck('currency')->countBy()->sortDesc()->keys()->first();
    $live = collect(\App\Modules\Billing\FeatureCatalogue::all())->filter(fn ($f) => $f['phase'] === null);
@endphp
<x-layouts.site :title="$platformName" description="Software for courier companies: your own address, team, roles and branding, with strict separation of every company's data.">
    <section class="lead-in"><div class="wrap grid">
        <div>
            <h1>Run your courier company on its own address</h1>
            <p class="big">Set up your company, invite your team and decide who can do what. Your data stays separate from every other company on the platform.</p>
        </div>
        <div class="label-card">
            <div class="row-a"><div><span class="cap">Ship to</span><span class="route">Your company</span></div><div><span class="cap">Service</span><span class="route">{{ $signupsOpen ? 'Open' : 'Closed' }}</span></div></div>
            @if ($signupsOpen)
                <form action="{{ route('central.signup') }}" method="get">
                    <label class="form-label" for="claim">Pick your web address</label>
                    <div class="input-group"><input class="form-control" id="claim" name="slug" data-slug="{{ route('central.signup.availability') }}" data-domain="{{ $domain }}" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="40"><span class="input-group-text">.{{ $domain }}</span></div>
                    <p class="answer" data-slug-answer data-hint="3 to 40 letters, numbers and hyphens" aria-live="polite">3 to 40 letters, numbers and hyphens</p>
                    <button class="btn btn-go" type="submit">Continue to sign-up</button>
                </form>
            @else
                <p class="p-3 m-0">New sign-ups are closed at the moment. Email us and we will tell you when they open.</p>
            @endif
        </div>
    </div></section>

    <section class="band" id="included"><div class="wrap">
        <h2>What you get today</h2>
        <p class="intro">These parts are finished and in use. The list grows with each release.</p>
        <div class="works">
            <div><h3>Your own address and brand</h3><p>Your team signs in at your company's address, with your logo and colours.</p></div>
            <div><h3>Roles that match courier work</h3><p>Start from 19 ready roles, from booking officer to cashier, and add your own.</p></div>
            <div><h3>A record of every change</h3><p>See who changed what, when and from where. Entries cannot be edited or removed.</p></div>
            <div><h3>Support only when you allow it</h3><p>Our staff cannot open your account until you approve a request. You choose when it ends.</p></div>
        </div>
    </div></section>

    <section class="band tint"><div class="wrap">
        <h2>What comes next, in this order</h2>
        <p class="intro">Not available yet. We list it so you know where the product is heading.</p>
        <ol class="ahead">
            @foreach ([
                ['Courier operations', 'Branches, merchants, booking, labels, tracking and reports'],
                ['Customer website', 'A public site, online booking and a merchant portal'],
                ['Network operations', 'Riders, bags, manifests, hub transfers and returns'],
                ['Finance', 'Pricing, cash on delivery, settlements and accounting'],
                ['Rider app', 'Android and iOS, with offline work and proof of delivery'],
                ['Integrations', 'API, webhooks, online shops, SMS and WhatsApp'],
                ['Advanced logistics', 'Route optimisation, customs and partner carriers'],
            ] as $i => [$name, $text])
                <li><span class="num">{{ $i + 1 }}</span><b>{{ $name }}</b><span>{{ $text }}</span></li>
            @endforeach
        </ol>
    </div></section>

    <section class="band" id="pricing"><div class="wrap">
        <h2>Pricing</h2>
        @if ($plans->isEmpty())
            <p class="intro">Plans are being prepared. Email us for an offer.</p>
        @else
            <p class="intro">Prices in {{ $currency }}. Pay by the month or by the year.</p>
            <div class="table-responsive" tabindex="0" role="region" aria-label="Plans and prices"><table class="table price-table">
                <thead><tr><th scope="col"><span class="visually-hidden">Feature</span></th>
                    @foreach ($plans as $plan)
                        @php $monthly = $plan->priceFor($currency, \App\Modules\Billing\Enums\BillingInterval::Monthly); $annual = $plan->priceFor($currency, \App\Modules\Billing\Enums\BillingInterval::Annual); @endphp
                        <th scope="col">{{ $plan->name }}<span class="amount num">{{ $monthly?->isZero() ? 'Free' : ($monthly ? Str::after($monthly->format(), ' ') : 'On request') }}</span>
                            <span class="soft fw-normal small">@if ($monthly?->isZero()){{ $plan->trial_days }} days @elseif ($monthly)a month @endif @if ($annual && ! $annual->isZero())<br>{{ Str::after($annual->format(), ' ') }} a year @endif</span></th>
                    @endforeach</tr></thead>
                <tbody>
                    <tr><th scope="row">Free trial</th>@foreach ($plans as $plan)<td>{{ $plan->trial_days ? $plan->trial_days.' days' : 'No' }}</td>@endforeach</tr>
                    @foreach ($live as $key => $feature)<tr><th scope="row">{{ $feature['label'] }}</th>@foreach ($plans as $plan)<td class="num">{{ $plan->describeFeature($key) }}</td>@endforeach</tr>@endforeach
                    @if ($signupsOpen)<tr><th scope="row"><span class="visually-hidden">Sign up</span></th>@foreach ($plans as $plan)<td><a class="btn btn-plain btn-sm" href="{{ route('central.signup', ['plan' => $plan->ulid]) }}">Choose<span class="visually-hidden"> {{ $plan->name }}</span></a></td>@endforeach</tr>@endif
                </tbody>
            </table></div>
        @endif
    </div></section>
</x-layouts.site>
