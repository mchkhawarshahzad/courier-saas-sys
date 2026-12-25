@props(['title'])
@php
    $brand = app(\App\Modules\Company\Brand::class)->current();
    $area = $shell['area'];
    $pages = collect($shell['nav'])->flatten(1)->map(fn ($i) => ['label' => __($i['label']), 'hint' => __('Page'), 'url' => route($i['route'])])
        ->concat(collect($shell['actions'])->map(fn ($a) => ['label' => __($a['label']), 'hint' => $a['key'], 'key' => $a['key'], 'url' => $a['url']]))->values();
@endphp
<x-layouts.base :title="$title" :live="$area === 'tenant' ? \App\Core\Support\LiveUpdates::settings() : null">
<div class="shell">
    <aside class="side" id="side" aria-label="{{ __('Main menu') }}">
        <a class="side-brand" href="{{ route($area.'.dashboard') }}" aria-label="{{ $brand['name'] }}"><x-brand-mark :brand="$brand" /></a>
        <nav class="side-nav">
            @foreach ($shell['nav'] as $group => $items)
                @if ($group)<div class="group" id="nav-{{ Str::slug($group) }}">{{ __($group) }}</div>@endif
                <ul class="list-unstyled m-0" @if ($group) aria-labelledby="nav-{{ Str::slug($group) }}" @endif>
                    @foreach ($items as $item)
                        <li><a href="{{ route($item['route']) }}" title="{{ __($item['label']) }}" @if (request()->routeIs($item['match'] ?? $item['route'])) aria-current="page" @endif>
                            <i class="bi bi-{{ $item['icon'] }}" aria-hidden="true"></i><span>{{ __($item['label']) }}</span>
                            @if ($item['count'] ?? 0)<span class="count" aria-label="{{ __(':n waiting', ['n' => $item['count']]) }}">{{ $item['count'] }}</span>@endif
                        </a></li>
                    @endforeach
                </ul>
            @endforeach
        </nav>
        <div class="side-foot">
            @unless ($brand['whiteLabel'] || $area === 'platform')<div class="px-2 pb-1"><span>{{ __('Powered by :name', ['name' => $platformName]) }}</span></div>@endunless
            <button type="button" class="btn" data-side-collapse aria-controls="side" aria-label="{{ __('Collapse menu') }}"><i class="bi bi-layout-sidebar" aria-hidden="true"></i><span>{{ __('Collapse menu') }}</span></button>
        </div>
    </aside>
    <div class="side-shade"></div>
    <div>
        @if ($shell['support'])
            <div class="support-bar">
                <div><strong>{{ __('Support session') }}</strong> · {{ __($shell['support']->levelLabel()) }} · {{ __('ends') }} @time($shell['support']->expires_at, 'H:i T')</div>
                <form method="post" action="{{ route('tenant.logout') }}">@csrf<button class="btn btn-sm btn-plain">{{ __('Leave') }}</button></form>
            </div>
        @endif
        <header class="top">
            <button type="button" class="btn btn-icon side-open" data-side-open aria-controls="side" aria-expanded="false" aria-label="{{ __('Open menu') }}"><i class="bi bi-list" aria-hidden="true"></i></button>
            <button type="button" class="top-search" data-palette-open aria-label="{{ __('Search or jump to') }}" aria-keyshortcuts="Control+K"><i class="bi bi-search" aria-hidden="true"></i><span>{{ __('Search or jump to') }}</span><kbd data-letters="Ctrl K"></kbd></button>
            <div class="ms-auto d-flex align-items-center gap-1">
                @if ($shell['actions'])
                    <div class="dropdown">
                        <button class="btn btn-icon" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{{ __('Quick actions') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            @foreach ($shell['actions'] as $action)
                                <li><a class="dropdown-item" href="{{ $action['url'] }}"><i class="bi bi-{{ $action['icon'] }}" aria-hidden="true"></i>{{ __($action['label']) }}<kbd class="ms-auto">{{ $action['key'] }}</kbd></a></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <button type="button" class="btn btn-icon" data-theme-toggle aria-label="{{ __('Dark mode') }}"><i class="bi bi-circle-half" aria-hidden="true"></i></button>
                <div class="dropdown">
                    <button class="btn btn-icon" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{{ __('Your account') }}"><span class="avatar" data-letters="{{ $shell['user']->initials() }}"></span></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li class="px-3 py-1"><strong>{{ $shell['user']->name }}</strong><div class="soft small">{{ $shell['subtitle'] }}</div></li>
                        <li><hr class="dropdown-divider"></li>
                        @unless ($shell['support'])<li><a class="dropdown-item" href="{{ route($area.'.profile') }}"><i class="bi bi-person" aria-hidden="true"></i>{{ __('Profile and password') }}</a></li>@endunless
                        <li><form method="post" action="{{ route($area.'.logout') }}">@csrf<button class="dropdown-item"><i class="bi bi-box-arrow-right" aria-hidden="true"></i>{{ __('Sign out') }}</button></form></li>
                    </ul>
                </div>
            </div>
        </header>
        <main class="content" id="main" tabindex="-1">
            @if ($shell['grace'])
                <div class="notice warn mb-3"><i class="bi bi-hourglass-split" aria-hidden="true"></i><p>{{ __('Your subscription needs renewal. Everything keeps working until') }} @time($shell['grace']->grace_ends_at, 'j F Y'). @can('subscription.view')<a href="{{ route('tenant.subscription') }}">{{ __('View subscription') }}</a>@endcan</p></div>
            @endif
            @foreach ($shell['announcements'] as $a)
                <div class="notice {{ $a->level }} mb-3">
                    <i class="bi bi-megaphone" aria-hidden="true"></i>
                    <div class="flex-grow-1"><strong>{{ $a->title }}</strong><p style="white-space:pre-line">{{ $a->body }}</p></div>
                    <form method="post" action="{{ route('tenant.announcements.dismiss', $a) }}">@csrf<button class="btn btn-sm btn-icon" aria-label="{{ __('Dismiss') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button></form>
                </div>
            @endforeach
            {{ $slot }}
        </main>
    </div>
</div>
<dialog class="palette" id="palette" aria-label="{{ __('Search') }}" data-pages="{{ $pages->toJson() }}" data-search="{{ $shell['search'] }}">
    <input type="text" role="combobox" aria-expanded="true" aria-controls="palette-list" aria-label="{{ __('Search') }}" placeholder="{{ $area === 'platform' ? 'Company, page or action' : __('Tracking number, name, page or action') }}" autocomplete="off">
    <ul id="palette-list" role="listbox" aria-label="{{ __('Results') }}"></ul>
    <p hidden>{{ __('Nothing found.') }}</p>
</dialog>
<dialog class="confirm" id="confirm" aria-labelledby="confirm-title">
    <form method="dialog"><h2 id="confirm-title"></h2><p class="soft m-0"></p>
        <div class="actions"><button class="btn btn-plain" value="cancel">{{ __('Cancel') }}</button><button class="btn btn-primary" value="ok"></button></div></form>
</dialog>
</x-layouts.base>
