<div><h2>{{ __('Sign in') }}</h2><x-form :action="route('tenant.'.$area.'.login')" scope="signin">
    <x-field name="email" type="email" label="Email" autocomplete="username" /><x-field name="password" type="password" label="Password" autocomplete="current-password" />
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2"><div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="remember" value="1" id="remember"><label class="form-check-label" for="remember">{{ __('Stay signed in') }}</label></div><a href="{{ route('tenant.'.$area.'.password.request') }}">{{ __('Forgot password?') }}</a></div>
    <button class="btn btn-primary">{{ __('Sign in') }}</button></x-form></div>
