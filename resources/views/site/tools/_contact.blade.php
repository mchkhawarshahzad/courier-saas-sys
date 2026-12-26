@php $d = $site->contact(); @endphp
<dl class="w-contact">
    @if ($d['phone'])<div><dt>{{ __('Phone') }}</dt><dd><a dir="ltr" href="tel:{{ preg_replace('/[^+0-9]/', '', $d['phone']) }}">{{ $d['phone'] }}</a></dd></div>@endif
    @if ($d['whatsapp'])<div><dt>WhatsApp</dt><dd><a dir="ltr" href="https://wa.me/{{ preg_replace('/\D/', '', $d['whatsapp']) }}" rel="noopener">{{ $d['whatsapp'] }}</a></dd></div>@endif
    @if ($d['email'])<div><dt>{{ __('Email') }}</dt><dd><a href="mailto:{{ $d['email'] }}">{{ $d['email'] }}</a></dd></div>@endif
    @if ($d['address'])<div><dt>{{ __('Address') }}</dt><dd><bdi>{{ $d['address'] }}</bdi></dd></div>@endif
    @if ($d['hours'])<div><dt>{{ __('Opening hours') }}</dt><dd><bdi>{{ $d['hours'] }}</bdi></dd></div>@endif
</dl>
