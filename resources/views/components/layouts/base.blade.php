@props(['title', 'bodyClass' => '', 'description' => null, 'bundle' => 'app', 'dir' => null, 'live' => null])
@php $dir ??= config('platform.site_locales.'.app()->getLocale().'.dir', 'ltr'); @endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if ($live)<meta name="live" content="{{ json_encode($live) }}">@endif
    <title>{{ $title === $brand['name'] ? $title : $title.' · '.$brand['name'] }}</title>
    @if ($description)<meta name="description" content="{{ $description }}">@endif
    <script nonce="{{ Vite::cspNonce() }}">
        (function (d) {
            d.dataset.bsTheme = localStorage.getItem('theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
            if (localStorage.getItem('side') === 'collapsed') d.classList.add('side-collapsed');
        })(document.documentElement);
    </script>
    @vite(["resources/css/{$bundle}".($dir === 'rtl' ? '.rtl' : '').'.scss', "resources/js/{$bundle}.js"])
    <style>{!! $brand['css'] !!}</style>
    @stack('scripts')
    {{ $head ?? '' }}
</head>
<body class="{{ $bodyClass }}">
    <a class="skip-link" href="#main">{{ __('Skip to content') }}</a>
    {{ $slot }}
    <div class="toasts">
        @if (session('status'))
            <div class="toast-note" role="status"><i class="bi bi-check-circle" aria-hidden="true"></i><div>{{ session('status') }}</div><button type="button" aria-label="{{ __('Dismiss') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>
        @endif
        @if (session('error'))
            <div class="toast-note bad" role="alert"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><div>{{ session('error') }}</div><button type="button" aria-label="{{ __('Dismiss') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>
        @endif
    </div>
</body>
</html>
