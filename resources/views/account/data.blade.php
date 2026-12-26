<x-layouts.account :title="__('Your data')">
    <x-page-head :title="__('Your data')" :text="__('Take along what belongs to your account, or have it erased.')" :back="route('tenant.account.profile')" :back-label="__('Profile and password')" />
    <div class="stack" style="max-width: 44rem">
        <section class="panel"><div class="panel-head"><h2>{{ __('Download') }}</h2></div><div class="panel-body">
            <p>{{ __('A file with your profile, addresses, parcels, messages and questions to us.') }}</p>
            <x-form :action="route('tenant.account.data.export')" scope="export"><x-field name="current_password" type="password" label="Your password" autocomplete="current-password" /><button class="btn btn-primary">{{ __('Download my data') }}</button></x-form></div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Erase my account') }}</h2></div><div class="panel-body">
            @if ($blockers)
                <p>{{ __('This is not possible yet:') }}</p><ul>@foreach ($blockers as $b)<li>{{ $b }}</li>@endforeach</ul><p class="mb-0">{{ __('Come back when that is finished, or write to us.') }}</p>
            @else
                <p>{{ __('Your account is closed and your name, number, email and addresses are removed from your parcels. Amounts and dates stay, because the law asks us to keep them. It cannot be undone.') }}</p>
                <x-form :action="route('tenant.account.data.erase')" scope="erase"><x-field name="current_password" type="password" label="Your password" autocomplete="current-password" />
                    <button class="btn btn-bad">{{ __('Erase my account and data') }}</button></x-form>
            @endif</div></section>
    </div>
</x-layouts.account>
