<x-dynamic-component :component="$area->layout()" :title="__('Profile and password')">
    <x-page-head :title="__('Profile and password')" :text="$account->email" />
    <div class="split even">
        <section class="panel"><div class="panel-head"><h2>{{ __('Your details') }}</h2></div><div class="panel-body">
            <x-form :action="$area->route('profile.update')" method="put" scope="details">
                <x-field name="name" label="Name" :value="$account->name" autocomplete="name" />
                @unless ($area->isPlatform())<x-field name="phone" type="tel" label="Phone" :value="$account->phone" optional autocomplete="tel" />@endunless
                @if ($area->hasLanguages())<x-field name="locale" label="Language" :options="array_map(fn ($l) => $l['name'], app(\App\Modules\Website\Site::class)->locales())" :value="$account->locale ?? app()->getLocale()" />@endif
                <button class="btn btn-primary" type="submit">{{ __('Save details') }}</button>
            </x-form></div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Password') }}</h2></div><div class="panel-body">
            <x-form :action="$area->route('profile.password')" method="put" scope="password">
                <x-field name="current_password" type="password" label="Current password" autocomplete="current-password" />
                <x-field name="password" type="password" label="New password" autocomplete="new-password" hint="At least 10 characters, with letters and numbers." />
                <x-field name="password_confirmation" type="password" label="Repeat new password" autocomplete="new-password" />
                <button class="btn btn-primary" type="submit">{{ __('Change password') }}</button>
            </x-form></div></section>
        @if (\App\Modules\Identity\TwoFactor::isFor($account))<section class="panel"><div class="panel-head"><h2>{{ __('Two-factor sign-in') }}</h2><x-tag :tone="$account->two_factor_at ? 'good' : 'mute'">{{ $account->two_factor_at ? __('On') : __('Off') }}</x-tag></div><div class="panel-body"><p>{{ __('Besides your password you enter a code that only your phone shows.') }}</p><a class="btn btn-plain" href="{{ $area->route('two-factor') }}">{{ $account->two_factor_at ? __('Change') : __('Set up') }}</a></div></section>@endif
        @if (request()->routeIs('tenant.account.*'))<section class="panel"><div class="panel-head"><h2>{{ __('Your data') }}</h2></div><div class="panel-body"><p>{{ __('Take along what belongs to your account, or have it erased.') }}</p><a class="btn btn-plain" href="{{ route('tenant.account.data') }}">{{ __('Open') }}</a></div></section>@endif
    </div>
</x-dynamic-component>
