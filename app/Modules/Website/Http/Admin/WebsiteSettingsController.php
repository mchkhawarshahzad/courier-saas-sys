<?php

namespace App\Modules\Website\Http\Admin;

use App\Modules\Website\Models\WebsiteMenu;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsiteSettings;
use App\Modules\Website\SafeHtml;
use App\Modules\Website\Site;
use App\Modules\Website\SiteSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Contact details, languages, menus and what the website offers. */
class WebsiteSettingsController
{
    private const PLACES = ['header' => 'Main menu', 'footer' => 'Footer columns', 'legal' => 'Bottom line'];

    public function __construct(private readonly Site $site, private readonly SiteSettings $settings) {}

    public function edit(): View
    {
        $drafts = WebsitePage::query()->where('status', 'draft')->toBase()->selectRaw('locale, COUNT(*) AS n')->groupBy('locale')->pluck('n', 'locale');

        return view('tenant.website.settings', ['site' => $this->site, 'settings' => $this->site->settings(), 'drafts' => $drafts, 'all' => config('platform.site_locales')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $locales = array_keys($this->site->locales());
        $data = $request->validate([
            'contact.phone' => ['nullable', 'string', 'max:40'], 'contact.email' => ['nullable', 'email:rfc', 'max:191'], 'contact.whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ]{7,}\z/'],
            'contact.address' => ['nullable', 'string', 'max:300'], 'contact.hours' => ['nullable', 'string', 'max:120'],
            ...collect(WebsiteSettings::SOCIAL)->mapWithKeys(fn ($l, $k) => ["social.{$k}" => ['nullable', 'url:https,http', 'max:191']])->all(),
            ...collect($locales)->flatMap(fn ($l) => ["texts.{$l}.tagline" => ['nullable', 'string', 'max:160'], "texts.{$l}.footer" => ['nullable', 'string', 'max:300']])->all(),
            'switches' => ['nullable', 'array:'.implode(',', array_keys(WebsiteSettings::SWITCHES))],
            'favicon' => ['nullable', 'file', 'mimes:png,ico', 'max:200', 'extensions:png,ico'], 'remove_favicon' => ['nullable', 'boolean'],
        ], ['contact.whatsapp.regex' => __('Enter the number with country code, such as +49 170 1234567.')]);

        $this->settings->update([
            'contact' => $data['contact'] ?? [], 'social' => array_filter($data['social'] ?? []), 'texts' => array_replace($this->site->settings()->texts, $data['texts'] ?? []),
            'switches' => collect(WebsiteSettings::SWITCHES)->map(fn ($s, $key) => (bool) ($data['switches'][$key] ?? false))->all(),
        ], $request->file('favicon'), $request->boolean('remove_favicon'));

        return back()->with('status', __('Website settings saved.'));
    }

    public function language(Request $request): RedirectResponse
    {
        $data = $request->validate(['language' => ['required', Rule::in(array_keys(config('platform.site_locales')))], 'do' => ['required', Rule::in(['add', 'remove', 'main'])]]);
        $name = config("platform.site_locales.{$data['language']}.name");

        if ($data['do'] === 'add') {
            $copied = $this->settings->addLanguage($data['language']);

            return redirect()->route('tenant.website.pages.index', ['language' => $data['language']])->with('status', $copied > 0
                ? __(':name added. :count pages wait here as drafts for your translation.', ['name' => $name, 'count' => $copied]) : __(':name added.', ['name' => $name]));
        }

        $data['do'] === 'main' ? $this->settings->makeMain($data['language']) : $this->settings->removeLanguage($data['language']);

        return back()->with('status', __('Languages saved.'));
    }

    public function menus(Request $request): View
    {
        $locales = $this->site->locales();
        $locale = is_string($request->query('language')) && isset($locales[$request->query('language')]) ? $request->query('language') : $this->site->settings()->default_locale;
        $menus = WebsiteMenu::query()->where('locale', $locale)->pluck('items', 'place');

        return view('tenant.website.menus', [
            'site' => $this->site, 'locale' => $locale, 'own' => $menus->isNotEmpty(),
            'props' => [
                'places' => collect(self::PLACES)->map(fn ($label, $place) => ['key' => $place, 'label' => __($label), 'nested' => $place !== 'legal', 'items' => $menus[$place] ?? []])->values(),
                'links' => $this->site->pages($locale)->map(fn (WebsitePage $p, string $key) => ['value' => "page:{$key}", 'label' => $p->title])->sortBy('label')->values(),
                'url' => route('tenant.website.menus.update'), 'locale' => $locale, 'dir' => $locales[$locale]['dir'],
            ],
        ]);
    }

    public function saveMenus(Request $request): JsonResponse
    {
        $link = fn ($a, $v, $fail) => SafeHtml::link($v) === null ? $fail(__('Enter a full address such as https://example.com, or start with / for a page of this site.')) : null;
        $data = $request->validate([
            'locale' => ['required', Rule::in(array_keys($this->site->locales()))], 'menus' => ['required', 'array:'.implode(',', array_keys(self::PLACES))],
            'menus.*' => ['present', 'array', 'list', 'max:8'], 'menus.*.*.label' => ['required', 'string', 'max:60'], 'menus.*.*.link' => ['nullable', 'string', 'max:300', $link],
            'menus.*.*.children' => ['present', 'array', 'list', 'max:12'], 'menus.*.*.children.*.label' => ['required', 'string', 'max:60'], 'menus.*.*.children.*.link' => ['required', 'string', 'max:300', $link],
        ], ['required' => __('This cannot be empty.')]);

        // Checked fields only, in a fixed shape.
        $item = fn (array $i) => ['label' => $i['label'], 'link' => $i['link'] ?? null];

        foreach ($data['menus'] as $place => $items) {
            $this->settings->saveMenu($place, $data['locale'], array_map(fn ($i) => $item($i) + ['children' => array_map($item, $i['children'])], $items));
        }

        return response()->json(['message' => __('Menus saved.')]);
    }
}
