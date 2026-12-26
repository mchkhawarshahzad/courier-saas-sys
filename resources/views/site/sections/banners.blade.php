@php $banners = $lists->banners(); @endphp
@if ($banners->isNotEmpty())<section class="w-band" @if (! empty($c['heading'])) aria-labelledby="{{ $at }}" @else aria-label="{{ __('News and offers') }}" @endif><div class="wrap">@include('site.sections._lead')<div class="w-banners">
    @foreach ($banners as $b)@php $url = $site->link($b->link); @endphp<article @class(['pictured' => $b->image])>@if ($b->image)<img src="{{ $site->image($b->image->ulid) }}" alt="" loading="lazy">@endif<h3>{{ $site->fill($b->heading) }}</h3>@if ($b->text)<p>{{ $site->fill($b->text) }}</p>@endif @if ($url && $b->link_label)<a class="btn {{ $b->image ? 'btn-light' : 'btn-primary' }}" href="{{ $url }}">{{ $b->link_label }}</a>@endif</article>@endforeach
</div></div></section>@endif
