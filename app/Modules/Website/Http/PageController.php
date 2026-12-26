<?php

namespace App\Modules\Website\Http;

use App\Modules\Identity\Http\AuthArea;
use App\Modules\Identity\Models\User;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Site;
use App\Modules\Website\SitePages;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PageController
{
    public function __construct(private readonly Site $site, private readonly SitePages $pages) {}

    public function home(): View
    {
        return $this->pages->standard('home', ['countries' => $this->countries()]);
    }

    public function branches(): View
    {
        return $this->pages->standard('branches', ['branches' => $this->pages->branches()]);
    }

    public function signIn(Request $request, string $area): View|RedirectResponse
    {
        $user = $request->user('web');

        return $user instanceof User && $user->type->value === $area ? redirect()->to(AuthArea::homeOf($user)) : $this->pages->standard("{$area}-login");
    }

    public function show(string $slug): View
    {
        $page = $this->site->page($slug) ?? abort(404);
        abort_unless($this->site->shows($page->kind), 404);

        return $this->pages->view($page);
    }

    /** Pictures of the website. Every other kind of file stays private. */
    public function media(Request $request, string $file, TenantStorage $storage): StreamedResponse
    {
        $stored = StoredFile::query()->whereIn('kind', ['website', 'favicon'])->where('ulid', $file)->firstOrFail();
        $response = $storage->response($stored);
        $response->headers->set('Cache-Control', 'public, max-age=31536000, immutable');

        return $response;
    }

    public function sitemap(): Response
    {
        $locales = array_keys($this->site->locales());
        $pages = WebsitePage::query()->where('status', 'published')->whereIn('locale', $locales)->orderBy('id')->get()
            ->filter(fn (WebsitePage $p) => $this->site->shows($p->kind) && ! in_array($p->kind, ['customer-login', 'merchant-login'], true));

        return response()->view('site.sitemap', ['groups' => $pages->groupBy(fn (WebsitePage $p) => $p->kind ?? $p->slug), 'site' => $this->site])->header('Content-Type', 'application/xml');
    }

    public function robots(): Response
    {
        return response("User-agent: *\nDisallow: /app\nDisallow: /account\nDisallow: /merchant/\n\nSitemap: ".$this->site->tenant()->url('/sitemap.xml')."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @return array<string, string> the company's country first */
    private function countries(): array
    {
        return QuoteController::countries($this->site->tenant()->country);
    }
}
