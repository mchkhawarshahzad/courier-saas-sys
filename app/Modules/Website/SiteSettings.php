<?php

namespace App\Modules\Website;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Website\Models\WebsiteMenu;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsiteSettings;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Contact details, languages, menus and what the website offers. */
class SiteSettings
{
    public function __construct(private readonly Site $site, private readonly PageEditor $pages, private readonly TenantStorage $storage, private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data */
    public function update(array $data, ?UploadedFile $favicon = null, bool $removeFavicon = false): void
    {
        DB::transaction(function () use ($data, $favicon, $removeFavicon) {
            $settings = $this->locked();
            $old = null;

            if ($favicon || $removeFavicon) {
                $old = $settings->favicon_file_id ? StoredFile::query()->find($settings->favicon_file_id) : null;
                $data['favicon_file_id'] = $favicon ? $this->storage->store($favicon, 'favicon')->id : null;
            }

            $settings->fill($data)->save();
            $this->audit->recordChanges('website.settings_updated', 'Updated the website settings', $settings);

            if ($old) {
                $this->storage->delete($old);
            }
        });
        $this->site->forget();
    }

    /** Copies every page of the main language as a draft to translate. The interface is translated already. */
    public function addLanguage(string $locale): int
    {
        return DB::transaction(function () use ($locale) {
            $settings = $this->locked();

            if (! in_array($locale, $settings->locales, true)) {
                $settings->update(['locales' => [...$settings->locales, $locale]]);
            }

            $have = WebsitePage::query()->where('locale', $locale)->pluck('slug')->all();
            $copied = 0;

            foreach (WebsitePage::query()->where('locale', $settings->default_locale)->whereNotIn('slug', $have)->with('sections')->get() as $page) {
                $copy = WebsitePage::create([...$page->only(['kind', 'slug', 'title', 'intro', 'seo_title', 'seo_description']), 'locale' => $locale, 'status' => 'draft']);
                $this->pages->write($copy, $page->sections->map(fn ($s) => $s->only(['type', 'is_visible', 'content']))->values()->all());
                $copied++;
            }

            $this->audit->record('website.language_added', "Added the website language {$locale}", $settings);
            $this->site->forget();

            return $copied;
        });
    }

    /** Hides the language. Its pages stay, in case it comes back. */
    public function removeLanguage(string $locale): void
    {
        DB::transaction(function () use ($locale) {
            $settings = $this->locked();

            if ($locale === $settings->default_locale) {
                throw new DomainRuleViolation(__('The main language cannot be removed.'));
            }

            $settings->update(['locales' => array_values(array_diff($settings->locales, [$locale]))]);
            $this->audit->record('website.language_removed', "Removed the website language {$locale}", $settings);
        });
        $this->site->forget();
    }

    public function makeMain(string $locale): void
    {
        DB::transaction(function () use ($locale) {
            $settings = $this->locked();
            $drafts = WebsitePage::query()->where('locale', $locale)->where('status', 'draft')->get()->filter(fn ($p) => PageKinds::isRequired($p->kind));

            if (! in_array($locale, $settings->locales, true) || $drafts->isNotEmpty() || WebsitePage::query()->where('locale', $locale)->whereNotNull('kind')->count() < count(PageKinds::all())) {
                throw new DomainRuleViolation(__('First publish these pages in that language: :pages.', ['pages' => $drafts->pluck('title')->implode(', ') ?: __('all standard pages')]));
            }

            $settings->update(['default_locale' => $locale]);
            $this->audit->record('website.main_language', "Made {$locale} the main website language", $settings);
        });
        $this->site->forget();
    }

    /** @param  list<array{label: string, link: ?string, children: list<array{label: string, link: string}>}>  $items */
    public function saveMenu(string $place, string $locale, array $items): void
    {
        WebsiteMenu::query()->updateOrCreate(['place' => $place, 'locale' => $locale], ['items' => $items]);
        $this->audit->record('website.menu_saved', "Saved the {$place} menu", null, [], ['language' => $locale, 'items' => count($items)]);
    }

    private function locked(): WebsiteSettings
    {
        $this->site->settings();

        return WebsiteSettings::query()->lockForUpdate()->firstOrFail();
    }
}
