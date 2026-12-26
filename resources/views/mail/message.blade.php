<x-mail::layout>
<x-slot:header><x-mail::header :url="$company->url('/')">{{ $company->name }}</x-mail::header></x-slot:header>
@foreach (preg_split('/\n\s*\n/', trim($text)) as $part)
{{-- One line per paragraph, escaped: names must not become markup. --}}
<p>{!! nl2br(e($part)) !!}</p>
@endforeach

@if ($url)
<x-mail::button :url="$url">{{ __('See the details') }}</x-mail::button>
@endif
<x-slot:footer><x-mail::footer>{{ $company->name }}@if ($stop) · [{{ __('No more emails about parcels') }}]({{ $stop }})@endif</x-mail::footer></x-slot:footer>
</x-mail::layout>
