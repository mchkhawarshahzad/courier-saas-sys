<x-layouts.auth :title="__('Enter your code')">
    <h1>{{ __('Enter your code') }}</h1>
    <p class="soft">{{ __('Open your authenticator app and type in the six digits it shows for :name.', ['name' => $area->name()]) }}</p>
    <x-form :action="$area->route('two-factor.answer')">
        <x-field name="code" label="Code" autocomplete="one-time-code" autofocus maxlength="40" hint="No phone at hand? One of your recovery codes works too." />
        <button class="btn btn-primary w-100" type="submit">{{ __('Sign in') }}</button>
    </x-form>
    <p class="mt-3 mb-0"><a href="{{ $area->route('login') }}">{{ __('Back to sign in') }}</a></p>
</x-layouts.auth>
