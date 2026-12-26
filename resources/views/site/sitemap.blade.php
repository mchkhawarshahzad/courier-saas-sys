{!! '<?xml version="1.0" encoding="UTF-8"?>' !!}
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">
@foreach ($groups as $pages)@foreach ($pages as $p)<url><loc>{{ $site->tenant()->url($site->path($p->slug, $p->locale)) }}</loc><lastmod>{{ $p->updated_at->toDateString() }}</lastmod>@if ($pages->count() > 1)@foreach ($pages as $other)<xhtml:link rel="alternate" hreflang="{{ $other->locale }}" href="{{ $site->tenant()->url($site->path($other->slug, $other->locale)) }}"/>@endforeach @endif</url>
@endforeach @endforeach
</urlset>
