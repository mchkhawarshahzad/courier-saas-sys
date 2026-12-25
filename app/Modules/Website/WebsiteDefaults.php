<?php

namespace App\Modules\Website;

use App\Modules\Website\Models\Faq;
use App\Modules\Website\Models\WebsiteMenu;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsiteSettings;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** The website a company starts with. Its words describe what the system does; anything only the company can know is left for the company to add. */
class WebsiteDefaults
{
    public function __construct(private readonly TenantContext $context, private readonly PageEditor $editor) {}

    /** Safe to run again: it adds what is missing and changes nothing. */
    public function install(Tenant $tenant): WebsiteSettings
    {
        return $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $settings = WebsiteSettings::query()->first();
            $fresh = $settings === null;
            $settings ??= WebsiteSettings::create([
                'default_locale' => 'en', 'locales' => ['en'], 'contact' => [], 'social' => [],
                'texts' => ['en' => ['tagline' => 'Parcels collected, tracked and delivered.', 'footer' => '© {company}']],
                'switches' => array_fill_keys(array_keys(WebsiteSettings::SWITCHES), true),
            ]);

            // Starter pages are English. A company with another main language already has all its pages.
            if ($settings->default_locale === 'en') {
                $have = WebsitePage::query()->where('locale', 'en')->pluck('kind')->all();

                foreach (array_diff_key(StarterContent::pages(), array_flip(array_filter($have))) as $kind => $page) {
                    $row = WebsitePage::create([
                        'kind' => $kind, 'locale' => 'en', 'slug' => PageKinds::all()[$kind]['slug'], 'title' => PageKinds::all()[$kind]['title'],
                        'intro' => $page['intro'] ?? null, 'seo_title' => $page['seo_title'] ?? null, 'seo_description' => $page['description'], 'status' => 'published', 'is_starter' => $page['starter'] ?? false,
                    ]);
                    $this->editor->write($row, SectionCatalogue::clean($page['sections']));
                }
            }

            if ($fresh) {
                foreach (StarterContent::menus() as $place => $items) {
                    WebsiteMenu::create(['place' => $place, 'locale' => 'en', 'items' => $items]);
                }

                foreach (StarterContent::faqs() as $i => [$topic, $question, $answer]) {
                    Faq::create(['locale' => 'en', 'position' => $i + 1, 'topic' => $topic, 'question' => $question, 'answer' => SafeHtml::rich("<p>{$answer}</p>")]);
                }
            }

            return $settings;
        }));
    }
}
