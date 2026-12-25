@props(['title', 'back' => null, 'backLabel' => null])
@php $brand = app(\App\Modules\Company\Brand::class)->current(); @endphp
<x-layouts.base :title="$title" body-class="rider">
<header class="rider-top"><a href="{{ route('tenant.rider.dashboard') }}" aria-label="{{ $brand['name'] }}"><x-brand-mark :brand="$brand" /></a><div class="ms-auto d-flex"><button type="button" class="btn btn-icon" data-theme-toggle aria-label="{{ __('Dark mode') }}"><i class="bi bi-circle-half" aria-hidden="true"></i></button><form method="post" action="{{ route('tenant.rider.logout') }}">@csrf<button class="btn btn-icon" aria-label="{{ __('Sign out') }}"><i class="bi bi-box-arrow-right" aria-hidden="true"></i></button></form></div></header>
<main class="rider-main" id="main" tabindex="-1">{{ $slot }}</main>
<nav class="rider-nav" aria-label="{{ __('Main menu') }}">@foreach ([['dashboard', 'Today', 'list-check', ['tenant.rider.dashboard', 'tenant.rider.runs.*', 'tenant.rider.stops.*']], ['cash', 'Cash', 'cash-coin', 'tenant.rider.cash'], ['history', 'Earlier runs', 'clock-history', 'tenant.rider.history'], ['profile', 'Profile', 'person', 'tenant.rider.profile']] as [$route, $label, $icon, $match])<a href="{{ route("tenant.rider.{$route}") }}" @if (request()->routeIs($match)) aria-current="page" @endif><i class="bi bi-{{ $icon }}" aria-hidden="true"></i>{{ __($label) }}</a>@endforeach</nav>
<dialog class="confirm" id="confirm" aria-labelledby="confirm-title"><form method="dialog"><h2 id="confirm-title"></h2><p class="soft m-0"></p><div class="actions"><button class="btn btn-plain" value="cancel">{{ __('Cancel') }}</button><button class="btn btn-primary" value="ok"></button></div></form></dialog>
<x-script-texts />
</x-layouts.base>
