<x-layouts.auth :title="__('Sign in')">
    <h1>{{ __('Sign in') }}</h1>
    <p class="soft">{{ $area->isPlatform() ? 'Platform administration' : __('Staff of :name', ['name' => $area->name()]) }}</p>
    <x-form :action="$area->route('login')">
        <x-field name="email" type="email" label="Email" autocomplete="username" autofocus />
        <x-field name="password" type="password" label="Password" autocomplete="current-password" />
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="remember" value="1" id="remember"><label class="form-check-label" for="remember">{{ __('Stay signed in') }}</label></div>
            <a href="{{ $area->route('password.request') }}">{{ __('Forgot password?') }}</a>
        </div>
        <button class="btn btn-primary w-100" type="submit">{{ __('Sign in') }}</button>
    </x-form>
    @unless ($area->isPlatform())<p class="mt-4 mb-0"><a href="{{ route('tenant.site.track') }}">{{ __('Track a shipment') }}</a></p>@endunless
</x-layouts.auth>
