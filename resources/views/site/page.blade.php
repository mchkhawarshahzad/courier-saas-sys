@php
    $title = $site->fill($page->seo_title ?: $page->title); $home = $page->kind === 'home';
    $contact = $site->contact(); $tenant = $site->tenant();
    $schema = $home ? array_filter(['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $tenant->name, 'url' => $tenant->url('/'), 'telephone' => $contact['phone'], 'email' => $contact['email'], 'address' => $contact['address'], 'sameAs' => array_values(array_filter($site->settings()->social)) ?: null]) : null;
    $tool = $page->kind && \App\Modules\Website\PageKinds::all()[$page->kind]['tool'] ? "site.tools.{$page->kind}" : null;
    $picture = $sections->map(fn ($s) => $s->content['image'] ?? null)->filter()->first();
@endphp
<x-layouts.website :title="$title" :description="$site->fill($page->seo_description)" :canonical="$canonical" :preview="$preview" :schema="$schema" :index="! isset($shipment) && ! in_array($page->kind, ['customer-login', 'merchant-login'], true)" :image="$picture ? $site->image($picture) : null">
    @if ($sections->first()?->type !== 'hero')<div class="w-title"><div class="wrap"><h1>{{ $site->fill($page->title) }}</h1>@if ($page->intro)<p>{{ $site->fill($page->intro) }}</p>@endif</div></div>@endif
    @if ($tool)<div class="w-tool"><div class="wrap">
        @if ($preview && ! in_array($page->kind, ['faq', 'customer-login', 'merchant-login'], true))<div class="notice"><i class="bi bi-info-circle" aria-hidden="true"></i><p>{{ __('The working part of this page appears here on the website.') }}</p></div>@else @include($tool)@endif
    </div></div>@endif
    @foreach ($sections as $section)@includeIf("site.sections.{$section->type}", ['c' => $section->content, 'at' => "s{$loop->iteration}"])@endforeach
</x-layouts.website>
