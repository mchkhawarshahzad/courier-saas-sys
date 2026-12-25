<x-layouts.auth :title="__('Forgot password')">
    <h1>{{ __('Forgot password') }}</h1>
    <p class="soft">{{ __('Enter your email and we will send a link to choose a new one.') }}</p>
    <x-form :action="$area->route('password.email')">
        <x-field name="email" type="email" label="Email" autocomplete="username" autofocus />
        <button class="btn btn-primary w-100" type="submit">{{ __('Send link') }}</button>
    </x-form>
    <p class="mt-3 mb-0"><a href="{{ $area->route('login') }}">{{ __('Back to sign in') }}</a></p>
</x-layouts.auth>
