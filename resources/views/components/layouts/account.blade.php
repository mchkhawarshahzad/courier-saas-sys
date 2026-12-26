@props(['title'])
@php $nav = [['dashboard', 'My shipments', ['tenant.account.dashboard', 'tenant.account.shipments.*']], ['messages.index', 'Messages', 'tenant.account.messages.*'], ['support.index', 'Support', 'tenant.account.support.*'], ['places.index', 'Pickup addresses', 'tenant.account.places.*'], ['recipients.index', 'Address book', 'tenant.account.recipients.*'], ['profile', 'Profile and password', 'tenant.account.profile']]; $site = app(\App\Modules\Website\Site::class); @endphp
<x-layouts.website :title="$title" :index="false">
    <div class="wrap w-account">
        <nav aria-label="{{ __('My account') }}">
            @if ($site->shows('book'))<a href="{{ $site->to('book') }}">{{ __('Book a shipment') }}</a>@endif
            @foreach ($nav as [$route, $label, $match])<a href="{{ route("tenant.account.{$route}") }}" @if (request()->routeIs($match)) aria-current="page" @endif>{{ __($label) }}</a>@endforeach
            <form method="post" action="{{ route('tenant.account.logout') }}">@csrf<button>{{ __('Sign out') }}</button></form>
        </nav>
        <div>{{ $slot }}</div>
    </div>
    <dialog class="confirm" id="confirm" aria-labelledby="confirm-title"><form method="dialog"><h2 id="confirm-title"></h2><p class="soft m-0"></p><div class="actions"><button class="btn btn-plain" value="cancel">{{ __('Cancel') }}</button><button class="btn btn-primary" value="ok"></button></div></form></dialog>
</x-layouts.website>
