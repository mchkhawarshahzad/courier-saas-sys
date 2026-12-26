@props(['title', 'broad' => false])
@php $brand = app(\App\Modules\Company\Brand::class)->current(); @endphp
<x-layouts.base :title="$title">
<div class="gate">
    <header class="gate-head"><x-brand-mark :brand="$brand" /></header>
    <main class="gate-main" id="main" tabindex="-1"><div @class(['gate-card', 'broad' => $broad])>{{ $slot }}</div></main>
    <footer class="gate-foot">
        <span>@unless ($brand['whiteLabel'] || app(\App\Tenancy\TenantContext::class)->isPlatform()){{ __('Powered by :name', ['name' => $platformName]) }}@endunless</span>
        <button type="button" class="btn btn-sm" data-theme-toggle><i class="bi bi-circle-half" aria-hidden="true"></i>{{ __('Dark mode') }}</button>
    </footer>
</div>
</x-layouts.base>
