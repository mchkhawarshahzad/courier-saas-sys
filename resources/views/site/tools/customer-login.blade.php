@if (session('sent'))@include('site.tools._sent', ['more' => __('The link lets you choose a password.')])
@else<div class="w-form even">@include('site.tools._signin', ['area' => 'account'])
    @if ($site->shows('customer-login'))<div><h2>{{ __('Open an account') }}</h2><p class="soft">{{ __('Keep your shipments together and save the addresses you use.') }}</p><x-form :action="$site->path('customer-login')" scope="register">@include('site.tools._trap')
        <x-field name="name" label="Name" autocomplete="name" /><x-field name="email" type="email" label="Email" autocomplete="email" /><x-field name="phone" type="tel" label="Phone" autocomplete="tel" optional /><button class="btn btn-plain">{{ __('Open account') }}</button></x-form></div>@endif</div>@endif
