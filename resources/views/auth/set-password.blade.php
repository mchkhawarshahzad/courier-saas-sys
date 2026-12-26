<x-layouts.auth :title="__('Choose a password')">
    @if ($account)
        <h1>{{ __('Choose a password') }}</h1>
        <p class="soft">{{ __('For :email', ['email' => $account->email]) }}</p>
        <x-form :action="$area->route('password.update', $token)">
            <input type="text" name="username" value="{{ $account->email }}" autocomplete="username" hidden>
            <x-field name="password" type="password" label="New password" autocomplete="new-password" hint="At least 10 characters, with letters and numbers." autofocus />
            <x-field name="password_confirmation" type="password" label="Repeat password" autocomplete="new-password" />
            <button class="btn btn-primary w-100" type="submit">{{ __('Save and sign in') }}</button>
        </x-form>
    @else
        <h1>{{ __('This link no longer works') }}</h1>
        <p>{{ __('It was already used or has expired. Ask for a new one below.') }}</p>
        <a class="btn btn-primary" href="{{ $area->route('password.request') }}">{{ __('Send a new link') }}</a>
    @endif
</x-layouts.auth>
