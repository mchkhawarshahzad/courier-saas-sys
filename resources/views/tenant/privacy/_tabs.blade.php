<nav class="tabs" aria-label="{{ __('Privacy sections') }}">
    <a href="{{ route('tenant.privacy') }}" @if (request()->routeIs('tenant.privacy')) aria-current="page" @endif>{{ __('Rules') }}</a>
    <a href="{{ route('tenant.privacy.person') }}" @if (request()->routeIs('tenant.privacy.person')) aria-current="page" @endif>{{ __('Request of a person') }}</a>
</nav>
