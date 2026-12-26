<?php

namespace App\Modules\Website\Http\Admin;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageEditor;
use App\Modules\Website\PageKinds;
use App\Modules\Website\SectionCatalogue;
use App\Modules\Website\Site;
use App\Modules\Website\SitePages;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Pages of the website and the page builder. */
class WebsitePageController
{
    public function __construct(private readonly Site $site, private readonly PageEditor $editor, private readonly TenantContext $context) {}

    public function index(Request $request): View
    {
        $locale = $this->locale($request);

        return view('tenant.website.pages', [
            'site' => $this->site, 'locale' => $locale, 'kinds' => PageKinds::all(),
            'pages' => WebsitePage::query()->where('locale', $locale)->with('editor')->get()
                ->sortBy(fn (WebsitePage $p) => $p->kind ? array_search($p->kind, array_keys(PageKinds::all()), true) : 1000)->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules(null, null) + ['locale' => ['required', Rule::in(array_keys($this->site->locales()))]], $this->messages());

        return redirect()->route('tenant.website.pages.edit', $this->editor->create($request->user(), $data));
    }

    public function edit(WebsitePage $page): View
    {
        return view('tenant.website.builder', [
            'page' => $page, 'site' => $this->site,
            'props' => [
                'page' => $page->only(['title', 'slug', 'intro', 'seo_title', 'seo_description', 'status', 'version', 'kind']),
                'sections' => $page->sections->map(fn ($s) => $s->only(['type', 'is_visible', 'content']))->values(),
                'catalogue' => SectionCatalogue::all(), 'links' => $this->links($page->locale), 'locked' => PageKinds::isRequired($page->kind),
                'urls' => ['save' => route('tenant.website.pages.update', $page), 'preview' => route('tenant.website.pages.preview', $page), 'media' => route('tenant.website.media.index'), 'upload' => route('tenant.website.media.store')],
                'dir' => config("platform.site_locales.{$page->locale}.dir"), 'lang' => $page->locale, 'company' => $this->site->tenant()->name,
                'address' => $this->site->tenant()->url($this->site->path($page->slug, $page->locale)),
            ],
        ]);
    }

    public function update(Request $request, WebsitePage $page): JsonResponse
    {
        $data = $request->validate($this->rules($page, $page->locale) + [
            'intro' => ['nullable', 'string', 'max:500'], 'seo_title' => ['nullable', 'string', 'max:120'], 'seo_description' => ['nullable', 'string', 'max:300'],
            'status' => ['required', Rule::in(['draft', 'published'])], 'version' => ['required', 'integer'], 'sections' => ['present', 'array', 'max:40'],
        ], $this->messages());
        $saved = $this->editor->save($request->user(), $page, $data, SectionCatalogue::clean($data['sections']));

        return response()->json(['version' => $saved->version, 'message' => $saved->isPublished() ? __('Saved. The page is live.') : __('Saved as a draft.')]);
    }

    public function destroy(WebsitePage $page): RedirectResponse
    {
        $this->editor->delete($page);

        return redirect()->route('tenant.website.pages.index', ['language' => $page->locale])->with('status', __(':name deleted.', ['name' => $page->title]));
    }

    /** The page as visitors will see it, whatever its state. */
    public function preview(WebsitePage $page, SitePages $pages): Response
    {
        $before = app()->getLocale();

        try {
            $this->site->useLocale($page->locale);

            return response($pages->view($page, [], true)->render());
        } finally {
            app()->setLocale($before);
        }
    }

    /** @return list<array{value: string, label: string}> */
    private function links(string $locale): array
    {
        return $this->site->pages($locale)->map(fn (WebsitePage $p, string $key) => ['value' => "page:{$key}", 'label' => $p->title])->sortBy('label')->values()->all();
    }

    private function locale(Request $request): string
    {
        $asked = $request->query('language');

        return is_string($asked) && isset($this->site->locales()[$asked]) ? $asked : $this->site->settings()->default_locale;
    }

    /** @return array<string, mixed> */
    private function rules(?WebsitePage $page, ?string $locale): array
    {
        return ['title' => ['required', 'string', 'max:120'], ...($page?->kind === null ? ['slug' => [
            'required', 'string', 'max:80', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*\z/', fn ($a, $v, $fail) => PageKinds::isReserved((string) $v) ? $fail(__('This address is already used by the website.')) : null,
            Rule::unique('website_pages')->ignore($page?->id)->where('tenant_id', $this->context->idOrFail())->where('locale', $locale ?? (string) request()->input('locale')),
        ]] : [])];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['slug.regex' => __('Use small letters, digits and hyphens.'), 'slug.unique' => __('Another page has this address.')];
    }
}
