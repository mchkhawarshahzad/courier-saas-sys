<x-dynamic-component :component="$area->layout()" :title="__('Two-factor sign-in')">
    <x-page-head :title="__('Two-factor sign-in')" :text="__('Besides your password you enter a code that only your phone shows.')" :back="$area->route('profile')" :back-label="__('Profile and password')" />
    @if ($required && ! $on)<div class="notice warn mb-3"><i class="bi bi-shield-lock" aria-hidden="true"></i><p>{{ __('Everybody here needs this. Set it up to go on.') }}</p></div>@endif
    @if ($codes = session('recovery_codes'))
        <section class="panel mb-3" style="max-width: 44rem"><div class="panel-head"><h2>{{ __('Your recovery codes') }}</h2></div><div class="panel-body"><p>{{ __('Each opens your account once, if your phone is lost. Print them or keep them in a password manager. They are not shown again.') }}</p>
            <ul class="mono list-unstyled mb-0" style="columns: 2; font-size: 1.125rem; line-height: 2">@foreach ($codes as $c)<li dir="ltr">{{ $c }}</li>@endforeach</ul></div></section>
    @endif
    <section class="panel" style="max-width: 44rem">
        @if ($on)
            <div class="panel-head"><h2>{{ __('It is on') }}</h2><x-tag tone="good">{{ __('On') }}</x-tag></div><div class="panel-body">
                <p>{{ __('Unused recovery codes: :n', ['n' => count((array) $account->two_factor_codes)]) }}</p>
                <x-form :action="$area->route('two-factor.codes')" scope="codes"><x-field name="current_password" type="password" label="Your password" autocomplete="current-password" /><div class="d-flex flex-wrap gap-2"><button class="btn btn-plain">{{ __('Make new recovery codes') }}</button>
                    @unless ($required)<button class="btn btn-bad" formaction="{{ $area->route('two-factor.off') }}">{{ __('Switch off') }}</button>@endunless</div></x-form></div>
        @elseif ($secret)
            <div class="panel-head"><h2>{{ __('Scan and confirm') }}</h2></div><div class="panel-body">
                <p>{{ __('1. Install an authenticator app on your phone, if you have none.') }}</p><p>{{ __('2. Scan this picture with it.') }}</p><div class="mb-3" style="width: 13rem">{!! $qr !!}</div>
                <details class="mb-3"><summary>{{ __('I cannot scan it') }}</summary><p class="mt-2 mb-0">{{ __('Type this key into the app:') }} <span class="mono text-break" dir="ltr">{{ trim(chunk_split($secret, 4, ' ')) }}</span></p></details>
                <x-form :action="$area->route('two-factor.confirm')"><x-field name="code" label="3. Enter the six digits it shows" inputmode="numeric" autocomplete="one-time-code" maxlength="40" /><button class="btn btn-primary">{{ __('Switch on') }}</button></x-form></div>
        @else
            <div class="panel-head"><h2>{{ __('It is off') }}</h2><x-tag>{{ __('Off') }}</x-tag></div><div class="panel-body"><p>{{ __('Whoever knows your password can open your account. With a second step they would need your phone too.') }}</p>
                <x-form :action="$area->route('two-factor.begin')"><x-field name="current_password" type="password" label="Your password" autocomplete="current-password" /><button class="btn btn-primary">{{ __('Set up') }}</button></x-form></div>
        @endif
    </section>
</x-dynamic-component>
