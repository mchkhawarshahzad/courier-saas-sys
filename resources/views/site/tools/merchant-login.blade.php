<div class="w-form even">@include('site.tools._signin', ['area' => 'portal'])
    @if ($site->shows('merchants'))<div><h2>{{ __('No merchant account yet?') }}</h2><p>{{ __('Apply online. We check your details and open the account.') }}</p><a class="btn btn-plain" href="{{ $site->to('merchants') }}">{{ __('Open a merchant account') }}</a></div>@endif</div>
