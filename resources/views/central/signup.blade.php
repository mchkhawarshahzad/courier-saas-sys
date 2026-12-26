<x-layouts.site title="Sign up" description="Create an account for your courier company.">
    <div class="wrap py-5" style="max-width:720px">
        <h1>Sign up your company</h1>
        @if (! $signupsOpen || $plans->isEmpty())
            <p>New sign-ups are closed at the moment.</p><a class="btn btn-plain" href="{{ route('central.home') }}">Back to the start page</a>
        @else
            <p class="soft">We review each company before opening its account. You choose a password after approval, from a link sent to your email.</p>
            <x-form :action="route('central.signup.store')" class="mt-4">
                <x-field name="company_name" label="Company name" data-slug-source autocomplete="organization" maxlength="120" />
                <x-field name="slug" label="Web address" :value="request('slug')" :append="'.'.config('platform.central_domain')" :data-slug="route('central.signup.availability')" :data-domain="config('platform.central_domain')" autocapitalize="none" spellcheck="false" autocomplete="off" maxlength="40" />
                <p class="form-text answer" style="margin-top:-.75rem" data-slug-answer data-hint="Your team signs in here. It cannot be changed later." aria-live="polite">Your team signs in here. It cannot be changed later.</p>
                <x-field name="country" label="Country" :options="$countries" placeholder-option="Choose a country" autocomplete="country" />
                <div class="row gx-3">
                    <div class="col-sm-6"><x-field name="owner_name" label="Your name" autocomplete="name" /></div>
                    <div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" autocomplete="tel" /></div>
                </div>
                <x-field name="email" type="email" label="Work email" autocomplete="email" />
                <fieldset class="mb-3"><legend class="form-label fs-6">Plan</legend>
                    <div class="d-grid gap-2">
                        @foreach ($plans as $plan)
                            @php $m = $plan->prices->firstWhere('billing_interval', \App\Modules\Billing\Enums\BillingInterval::Monthly); @endphp
                            <label class="choice"><span class="d-flex gap-2"><input class="form-check-input" type="radio" name="plan" value="{{ $plan->ulid }}" @checked(old('plan', $chosenPlan ?? $plans->first()->ulid) === $plan->ulid)>
                                <span class="flex-grow-1"><strong>{{ $plan->name }}</strong>@if ($plan->description)<span class="d-block soft small">{{ $plan->description }}</span>@endif</span>
                                <span class="num text-nowrap">{{ $m ? ($m->money()->isZero() ? 'Free' : $m->money()->format().' / month') : 'On request' }}</span></span></label>
                        @endforeach
                    </div>@error('plan')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </fieldset>
                <x-field name="interval" label="Billing" :options="['monthly' => 'Monthly', 'annual' => 'Annually']" value="monthly" />
                <div hidden aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
                <button class="btn btn-primary btn-lg" type="submit">Send sign-up</button>
            </x-form>
        @endif
    </div>
</x-layouts.site>
