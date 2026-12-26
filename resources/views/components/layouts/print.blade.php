@props(['title'])
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ config('platform.site_locales.'.app()->getLocale().'.dir', 'ltr') }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $title }}</title>
<style>
* { box-sizing: border-box; } body { margin: 0; background: #dfe5e8; color: #000; font: 9.5pt/1.3 Arial, Helvetica, sans-serif; }
.bar { position: sticky; top: 0; z-index: 2; background: #14222a; color: #fff; padding: 10px 16px; display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; font-size: 14px; } .bar button, .bar a { font: inherit; padding: 7px 14px; border-radius: 5px; border: 1px solid #fff; background: none; color: #fff; text-decoration: none; cursor: pointer; } .bar button { background: #fff; color: #14222a; } .bar span { margin-inline-end: auto; }
.mono { font-family: "Courier New", monospace; } .barcode { display: block; width: 100%; } .qr { display: block; } h1, h2, p { margin: 0; }
@media print { body { background: none; } .bar { display: none; } }
{{ $style }}
</style></head><body>
<div class="bar"><span>{{ $title }}</span>{{ $tools ?? '' }}<button type="button" id="print">{{ __('Print') }}</button></div>
<main>{{ $slot }}</main>
<script nonce="{{ Vite::cspNonce() }}">document.getElementById('print').addEventListener('click', () => print());</script>
</body></html>
