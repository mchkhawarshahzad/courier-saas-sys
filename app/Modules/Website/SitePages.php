<?php

namespace App\Modules\Website;

use App\Modules\Branches\Models\Branch;
use App\Modules\Website\Models\Faq;
use App\Modules\Website\Models\Testimonial;
use App\Modules\Website\Models\WebsiteBanner;
use App\Modules\Website\Models\WebsitePage;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Turns a stored page into the page a visitor sees. */
class SitePages
{
    public function __construct(private readonly Site $site) {}

    /** @param  array<string, mixed>  $data  for the working part of the page */
    public function standard(string $kind, array $data = []): View
    {
        $page = $this->site->shows($kind) ? $this->site->pages()->get($kind) : null;

        return $page ? $this->view($page, $data) : throw new NotFoundHttpException;
    }

    /** @param  array<string, mixed>  $data */
    public function view(WebsitePage $page, array $data = [], bool $preview = false): View
    {
        $this->alternatives($page);

        return view('site.page', [
            'site' => $this->site, 'page' => $page, 'preview' => $preview,
            'sections' => $page->sections()->when(! $preview, fn ($q) => $q->where('is_visible', true))->get(),
            // A page shown because its translation is missing belongs to its own language.
            'canonical' => $this->site->tenant()->url($this->site->path($page->slug, $page->locale)),
            'lists' => $this, ...$data,
        ]);
    }

    /** @return Collection<int, Faq> */
    public function faqs(?string $topic = null): Collection
    {
        return $this->inLanguage(fn ($locale) => Faq::query()->shown($locale)->when($topic, fn ($q) => $q->where('topic', $topic))->get());
    }

    /** @return Collection<int, Testimonial> */
    public function testimonials(): Collection
    {
        return $this->inLanguage(fn ($locale) => Testimonial::query()->shown($locale)->limit(12)->get());
    }

    /** @return Collection<int, WebsiteBanner> */
    public function banners(): Collection
    {
        return $this->inLanguage(fn ($locale) => WebsiteBanner::query()->shown($locale)->with('image')->limit(6)->get());
    }

    /** @return Collection<int, Branch> */
    public function branches(): Collection
    {
        return Branch::query()->where('is_active', true)->orderBy('city')->orderBy('name')->get()->toBase();
    }

    /**
     * The main language stands in when nothing was written in this one.
     *
     * @template T
     *
     * @param  callable(string): Collection<int, T>  $find
     * @return Collection<int, T>
     */
    private function inLanguage(callable $find): Collection
    {
        $found = $find($this->site->locale());

        return $found->isEmpty() && ! $this->site->isMain($this->site->locale()) ? $find($this->site->settings()->default_locale) : $found;
    }

    private function alternatives(WebsitePage $page): void
    {
        $same = WebsitePage::query()->where('status', 'published')->when($page->kind, fn ($q, $kind) => $q->where('kind', $kind), fn ($q) => $q->where('slug', $page->slug))->pluck('slug', 'locale');

        foreach (array_keys($this->site->locales()) as $locale) {
            // Standard pages work in every language; others need their translation.
            if ($same->has($locale) || $page->kind !== null) {
                $this->site->alternatives[$locale] = $this->site->path($same[$locale] ?? $page->slug, $locale);
            }
        }

        $this->site->translated = $same->keys()->intersect(array_keys($this->site->locales()))->values()->all();
    }
}
