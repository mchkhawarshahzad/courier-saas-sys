@php $voices = $lists->testimonials(); @endphp
@if ($voices->isNotEmpty())<section class="w-band"><div class="wrap">@include('site.sections._lead')<div class="w-voices">@foreach ($voices as $v)<figure><blockquote>{{ $v->quote }}</blockquote><figcaption><strong>{{ $v->author }}</strong>{{ $v->role }}</figcaption></figure>@endforeach</div></div></section>@endif
