<?php

namespace App\Modules\Website;

use App\Modules\Branches\Models\Branch;
use App\Modules\Branches\Models\BranchCoverage;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Website\Models\WebsiteMenu;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsiteSettings;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantCache;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/** The website of the current company, in the language of this request. Held for one request. */
class Site
{
    private ?WebsiteSettings $settings = null;

    private ?string $locale = null;

    /** @var array<string, string> language => page the visitor is on, for the language switch */
    public array $alternatives = [];

    /** @var list<string> languages this page is really written in */
    public array $translated = [];

    /** @var array<string, Collection<string, WebsitePage>> */
    private array $pages = [];

    public function __construct(private readonly TenantContext $context, private readonly TenantCache $cache) {}

    public function tenant(): Tenant
    {
        return $this->context->tenantOrFail();
    }

    public function settings(): WebsiteSettings
    {
        return $this->settings ??= WebsiteSettings::query()->first() ?? app(WebsiteDefaults::class)->install($this->tenant());
    }

    public function forget(): void
    {
        $this->settings = null;
        $this->pages = [];
    }

    public function locale(): string
    {
        return $this->locale ?? $this->settings()->default_locale;
    }

    public function useLocale(string $locale): void
    {
        $this->locale = $locale;
        app()->setLocale($locale);
    }

    /** @return array<string, array{name: string, dir: string}> languages this website offers, main one first */
    public function locales(): array
    {
        $all = config('platform.site_locales');
        $main = $this->settings()->default_locale;

        return array_intersect_key([$main => $all[$main], ...$all], array_flip([$main, ...$this->settings()->locales]));
    }

    public function isMain(string $locale): bool
    {
        return $locale === $this->settings()->default_locale;
    }

    /** @param  array<string, mixed>  $query */
    public function path(string $slug = '', ?string $locale = null, array $query = []): string
    {
        $locale ??= $this->locale();
        $path = '/'.trim(($this->isMain($locale) ? '' : $locale).'/'.ltrim($slug, '/'), '/');

        return $path.($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * Address of a standard page.
     *
     * @param  array<string, mixed>  $query
     */
    public function to(string $kind, array $query = []): string
    {
        return $this->path(PageKinds::all()[$kind]['slug'], null, $query);
    }

    /** Turns a stored link into an address, or null when its page is gone, hidden or switched off. */
    public function link(?string $link): ?string
    {
        $link = SafeHtml::link($link);

        if ($link === null || ! str_starts_with($link, 'page:')) {
            return $link;
        }

        $key = substr($link, 5);
        $page = $this->pages()->get($key);

        return $page && $this->shows($key) ? $this->path($page->slug) : null;
    }

    /** Whether the company offers what this page is for. */
    public function shows(?string $kind): bool
    {
        $switch = PageKinds::all()[$kind]['switch'] ?? ($kind === 'customer-login' ? 'accounts' : null);

        return $switch === null || $this->settings()->offers($switch);
    }

    /** @return Collection<string, WebsitePage> published pages by kind or address, with the main language where a translation is missing */
    public function pages(?string $locale = null): Collection
    {
        $locale ??= $this->locale();

        return $this->pages[$locale] ??= WebsitePage::query()->where('status', 'published')
            ->whereIn('locale', array_unique([$this->settings()->default_locale, $locale]))
            ->get()->sortBy(fn (WebsitePage $p) => $p->locale === $locale ? 1 : 0)
            ->keyBy(fn (WebsitePage $p) => $p->kind ?? $p->slug)->toBase();
    }

    public function page(string $slug): ?WebsitePage
    {
        return $this->pages()->firstWhere('slug', $slug);
    }

    /** @return list<array{label: string, url: ?string, children: list<array{label: string, url: string}>}> */
    public function menu(string $place): array
    {
        $menus = WebsiteMenu::query()->where('place', $place)->whereIn('locale', [$this->locale(), $this->settings()->default_locale])->get()->keyBy('locale');
        $menu = $menus->get($this->locale()) ?? $menus->first();
        $shown = [];

        foreach ($menu->items ?? [] as $item) {
            $children = array_values(array_filter(array_map(
                fn ($c) => ($url = $this->link($c['link'])) === null ? null : ['label' => $this->fill($c['label']), 'url' => $url], $item['children'] ?? []
            )));
            $url = $this->link($item['link'] ?? null);

            if ($url !== null || $children !== []) {
                $shown[] = ['label' => $this->fill($item['label']), 'url' => $url, 'children' => $children];
            }
        }

        return $shown;
    }

    /** @return array<string, ?string> what the website shows, falling back to the company profile */
    public function contact(): array
    {
        $tenant = $this->tenant();
        $own = $this->settings()->contact;

        return [
            'phone' => ($own['phone'] ?? null) ?: $tenant->phone, 'email' => ($own['email'] ?? null) ?: $tenant->email,
            'whatsapp' => $own['whatsapp'] ?? null, 'hours' => $own['hours'] ?? null,
            'address' => ($own['address'] ?? null) ?: (implode(', ', array_filter([$tenant->address, $tenant->city])) ?: null),
        ];
    }

    public function text(string $key): ?string
    {
        $texts = $this->settings()->texts;

        return $this->fill($texts[$this->locale()][$key] ?? $texts[$this->settings()->default_locale][$key] ?? null);
    }

    /** Puts the company's own details into text that uses {company}, {city}, {phone} or {email}. */
    public function fill(?string $text, bool $html = false): ?string
    {
        if ($text === null || ! str_contains($text, '{')) {
            return $text;
        }

        $contact = $this->contact();
        $values = ['{company}' => $this->tenant()->name, '{city}' => $this->tenant()->city, '{phone}' => $contact['phone'], '{email}' => $contact['email']];

        return strtr($text, array_map(fn ($v) => $html ? e((string) $v) : (string) $v, $values));
    }

    public function image(?string $ulid): ?string
    {
        return $ulid === null ? null : route('tenant.media', $ulid);
    }

    public function favicon(): ?string
    {
        $file = $this->settings()->favicon_file_id ? StoredFile::query()->find($this->settings()->favicon_file_id) : null;

        return $file ? route('tenant.media', $file->ulid) : null;
    }

    /** Counted from the company's records and kept for ten minutes. Null hides the figure. */
    public function figure(string $source): ?string
    {
        $value = $this->cache->remember("site-figure:{$source}", 600, fn () => match ($source) {
            'delivered' => Shipment::query()->where('category', 'delivered')->count(),
            'branches' => Branch::query()->where('is_active', true)->count(),
            'cities' => $this->cities()->count(),
            'merchants' => Merchant::query()->where('status', 'active')->count(),
            'on_time' => $this->onTime(),
            default => 0,
        });

        return $value > 0 ? number_format($value).($source === 'on_time' ? '%' : '') : null;
    }

    /** @return Collection<int, \stdClass> country and city */
    public function cities(): Collection
    {
        return BranchCoverage::query()->where('delivery', true)->whereIn('branch_id', Branch::query()->where('is_active', true)->select('id'))
            ->toBase()->select('country', 'city')->distinct()->orderBy('city')->get();
    }

    private function onTime(): int
    {
        $row = Shipment::query()->where('delivered_at', '>=', now()->subDays(90))->whereNotNull('expected_delivery_at')
            ->toBase()->selectRaw('COUNT(*) AS n, SUM(delivered_at <= expected_delivery_at) AS good')->first();

        // Too few deliveries say nothing.
        return $row && $row->n >= 20 ? (int) floor($row->good * 100 / $row->n) : 0;
    }
}
