@props(['title', 'description' => null])
@php $brand = app(\App\Modules\Company\Brand::class)->current(); @endphp
<x-layouts.base :title="$title" :description="$description" body-class="site">
    <header class="site-head"><div class="wrap">
        <a class="site-brand" href="{{ route('central.home') }}"><x-brand-mark :brand="$brand" /></a>
        <nav class="links" aria-label="Main">
            <a href="{{ route('central.home') }}#included">What you get</a>
            <a href="{{ route('central.home') }}#pricing">Pricing</a>
            <a class="btn btn-primary" href="{{ route('central.signup') }}">Sign up</a>
        </nav>
    </div></header>
    <main id="main" tabindex="-1">{{ $slot }}</main>
    <footer class="site-foot"><div class="wrap d-flex flex-wrap justify-content-between align-items-center gap-3">
        <span>{{ $platformName }} · <a href="mailto:{{ app(\App\Core\Settings\PlatformSettings::class)->get('support_email') }}">{{ app(\App\Core\Settings\PlatformSettings::class)->get('support_email') }}</a></span>
        <button type="button" class="btn btn-sm" data-theme-toggle><i class="bi bi-circle-half" aria-hidden="true"></i>Dark mode</button>
    </div></footer>
</x-layouts.base>
