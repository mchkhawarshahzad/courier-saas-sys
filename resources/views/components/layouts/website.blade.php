@props(['title', 'description' => null, 'canonical' => null, 'preview' => false, 'index' => true, 'image' => null, 'schema' => null])
@php
    $site = app(\App\Modules\Website\Site::class);
    $brand = app(\App\Modules\Company\Brand::class)->current();
    $locales = $site->locales(); $locale = $site->locale(); $settings = $site->settings(); $contact = $site->contact();
    $user = auth('web')->user(); $type = $user?->type->value;
    $area = $user && in_array($type, ['customer', 'merchant'], true) ? \App\Modules\Identity\Http\AuthArea::homeOf($user) : null;
    $url = fn (string $code) => $site->alternatives[$code] ?? $site->path('', $code);
@endphp
<x-layouts.base :title="$title" :description="$description" bundle="site" body-class="web web-body" :dir="$locales[$locale]['dir'] ?? 'ltr'">
    <x-slot:head>
        @if (! $index || $preview)<meta name="robots" content="noindex">@endif
        @if ($canonical)<link rel="canonical" href="{{ $canonical }}"><meta property="og:url" content="{{ $canonical }}">@endif
        @if ($canonical && count($site->translated) > 1)@foreach ($site->translated as $code)<link rel="alternate" hreflang="{{ $code }}" href="{{ $site->tenant()->url($url($code)) }}">@endforeach @if (in_array($settings->default_locale, $site->translated, true))<link rel="alternate" hreflang="x-default" href="{{ $site->tenant()->url($url($settings->default_locale)) }}">@endif @endif
        <meta property="og:type" content="website"><meta property="og:site_name" content="{{ $brand['name'] }}"><meta property="og:title" content="{{ $title }}"><meta property="og:locale" content="{{ $locale }}">
        @if ($description)<meta property="og:description" content="{{ $description }}">@endif
        @if ($image)<meta property="og:image" content="{{ $image }}">@endif
        @if ($icon = $site->favicon())<link rel="icon" href="{{ $icon }}">@endif
        @if ($schema)<script type="application/ld+json" nonce="{{ Vite::cspNonce() }}">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>@endif
    </x-slot:head>
    @if ($preview)<div class="w-preview" role="status">{{ __('Preview. Visitors see this page only after it is published.') }}</div>@endif
    <div class="w-util"><div class="wrap">
        @if ($contact['phone'])<a href="tel:{{ preg_replace('/[^+0-9]/', '', $contact['phone']) }}"><i class="bi bi-telephone" aria-hidden="true"></i><span dir="ltr">{{ $contact['phone'] }}</span></a>@endif
        @if ($contact['hours'])<span class="hours">{{ $contact['hours'] }}</span>@endif
        <div class="w-util-end">
            @if ($area)<a href="{{ $area }}"><i class="bi bi-person" aria-hidden="true"></i>{{ $type === 'merchant' ? __('Merchant portal') : __('My account') }}</a>
            @else
                @if ($site->shows('customer-login'))<a href="{{ $site->to('customer-login') }}"><i class="bi bi-person" aria-hidden="true"></i>{{ __('Customer sign-in') }}</a>@endif
                <a href="{{ $site->to('merchant-login') }}"><i class="bi bi-shop" aria-hidden="true"></i>{{ __('Merchant sign-in') }}</a>
            @endif
            @if (count($locales) > 1)<div class="dropdown"><button type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{{ __('Language') }}: {{ $locales[$locale]['name'] }}"><i class="bi bi-globe2" aria-hidden="true"></i>{{ $locales[$locale]['name'] }}</button>
                <ul class="dropdown-menu dropdown-menu-end">@foreach ($locales as $code => $l)<li><a class="dropdown-item" lang="{{ $code }}" dir="{{ $l['dir'] }}" hreflang="{{ $code }}" href="{{ $url($code) }}" @if ($code === $locale) aria-current="true" @endif>{{ $l['name'] }}</a></li>@endforeach</ul></div>@endif
        </div>
    </div></div>
    <header class="w-head"><div class="wrap">
        <a class="w-brand" href="{{ $site->path() }}"><x-brand-mark :brand="$brand" /></a>
        <button type="button" class="btn btn-icon w-toggle" data-nav-toggle aria-controls="site-nav" aria-expanded="false" aria-label="{{ __('Menu') }}"><i class="bi bi-list" aria-hidden="true"></i></button>
        <nav class="w-nav" id="site-nav" aria-label="{{ __('Main menu') }}">
            <ul>@foreach ($site->menu('header') as $item)<li @class(['dropdown' => $item['children']])>
                @if ($item['children'])<button type="button" class="w-link" data-bs-toggle="dropdown" aria-expanded="false">{{ $item['label'] }}<i class="bi bi-chevron-down" aria-hidden="true"></i></button><ul class="dropdown-menu">@foreach ($item['children'] as $child)<li><a class="dropdown-item" href="{{ $child['url'] }}">{{ $child['label'] }}</a></li>@endforeach</ul>
                @else<a class="w-link" href="{{ $item['url'] }}" @if ($item['url'] === request()->getPathInfo()) aria-current="page" @endif>{{ $item['label'] }}</a>@endif</li>@endforeach</ul>
            @if ($site->shows('book'))<a class="btn btn-primary" href="{{ $site->to('book') }}">{{ __('Book a shipment') }}</a>@endif
        </nav>
    </div></header>
    <main id="main" tabindex="-1">{{ $slot }}</main>
    <footer class="w-foot"><div class="wrap">
        <div class="cols">
            <div class="lead-col"><div class="w-brand"><x-brand-mark :brand="$brand" /></div>@if ($line = $site->text('tagline'))<p>{{ $line }}</p>@endif
                @if ($social = array_intersect_key(array_filter($settings->social), \App\Modules\Website\Models\WebsiteSettings::SOCIAL))<div class="social">@foreach ($social as $key => $link)<a href="{{ $link }}" rel="noopener" aria-label="{{ \App\Modules\Website\Models\WebsiteSettings::SOCIAL[$key] }}"><i class="bi bi-{{ $key === 'x' ? 'twitter-x' : $key }}" aria-hidden="true"></i></a>@endforeach</div>@endif</div>
            @foreach ($site->menu('footer') as $item)<div><h2>@if ($item['url'])<a href="{{ $item['url'] }}">{{ $item['label'] }}</a>@else{{ $item['label'] }}@endif</h2><ul>@foreach ($item['children'] as $child)<li><a href="{{ $child['url'] }}">{{ $child['label'] }}</a></li>@endforeach</ul></div>@endforeach
        </div>
        <div class="end">@if ($line = $site->text('footer'))<span>{{ $line }}</span>@endif
            @foreach ($site->menu('legal') as $item)@if ($item['url'])<a href="{{ $item['url'] }}">{{ $item['label'] }}</a>@endif @endforeach
            <span class="last d-flex flex-wrap gap-3 align-items-center">@unless ($brand['whiteLabel'])<span>{{ __('Powered by :name', ['name' => $platformName]) }}</span>@endunless<a href="{{ route('tenant.login') }}">{{ __('Staff sign-in') }}</a><button type="button" data-theme-toggle><i class="bi bi-circle-half" aria-hidden="true"></i>{{ __('Dark mode') }}</button></span></div>
    </div></footer>
</x-layouts.base>
