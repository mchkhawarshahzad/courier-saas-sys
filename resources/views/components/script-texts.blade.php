{{-- What the scripts of this page say, in the language of the page. Keys are listed in lang/scripts.json. --}}
@if (app()->getLocale() !== 'en')
@php $keys = json_decode((string) file_get_contents(lang_path('scripts.json')), true); @endphp
<script type="application/json" id="texts">{!! json_encode(array_combine($keys, array_map(__(...), $keys)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
@endif
