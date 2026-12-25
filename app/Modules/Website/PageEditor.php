<?php

namespace App\Modules\Website;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Models\User;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsiteSection;
use Illuminate\Support\Facades\DB;

/** Every change to a page passes through here. */
class PageEditor
{
    public function __construct(private readonly AuditLogger $audit, private readonly Site $site) {}

    /**
     * @param  array{title: string, slug?: ?string, intro?: ?string, seo_title?: ?string, seo_description?: ?string, status: string, version: int}  $data
     * @param  list<array{type: string, is_visible: bool, content: array<string, mixed>}>  $sections  from SectionCatalogue::clean()
     */
    public function save(User $actor, WebsitePage $page, array $data, array $sections): WebsitePage
    {
        return DB::transaction(function () use ($actor, $page, $data, $sections) {
            $locked = WebsitePage::query()->lockForUpdate()->findOrFail($page->id);

            if ($locked->version !== $data['version']) {
                throw new DomainRuleViolation(__(':name has changed this page since you opened it. Copy your text, reload the page and add it again.', ['name' => $locked->editor->name ?? __('Someone')]));
            }

            if ($data['status'] !== 'published' && PageKinds::isRequired($locked->kind)) {
                throw new DomainRuleViolation(__('This page cannot be hidden, because other parts of the website need it.'));
            }

            $before = $locked->only(['title', 'slug', 'status']);
            $locked->fill([
                ...collect($data)->only(['title', 'intro', 'seo_title', 'seo_description', 'status'])->all(),
                'slug' => $locked->kind === null ? $data['slug'] : $locked->slug,
                'version' => $locked->version + 1, 'is_starter' => false, 'updated_by' => $actor->id,
            ])->save();
            $this->write($locked, $sections);
            $this->audit->record('website.page_saved', "Saved the page {$locked->title}", $locked, $before, [...$locked->only(['title', 'slug', 'status']), 'language' => $locked->locale, 'sections' => count($sections)]);
            $this->site->forget();

            return $locked;
        });
    }

    /** @param  array{title: string, slug: string, locale: string}  $data */
    public function create(User $actor, array $data): WebsitePage
    {
        return DB::transaction(function () use ($actor, $data) {
            $page = WebsitePage::create([...$data, 'status' => 'draft', 'updated_by' => $actor->id]);
            $this->write($page, [['type' => 'text', 'is_visible' => true, 'content' => ['heading' => null, 'body' => '']]]);
            $this->audit->record('website.page_created', "Created the page {$page->title}", $page);

            return $page;
        });
    }

    public function delete(WebsitePage $page): void
    {
        if ($page->kind !== null) {
            throw new DomainRuleViolation(__('Standard pages cannot be deleted. Set the page to draft to hide it.'));
        }

        DB::transaction(function () use ($page) {
            $this->audit->record('website.page_deleted', "Deleted the page {$page->title}", $page, $page->only(['title', 'slug', 'locale']));
            $page->delete();
        });
    }

    /** @param  list<array{type: string, is_visible: bool, content: array<string, mixed>}>  $sections */
    public function write(WebsitePage $page, array $sections): void
    {
        WebsiteSection::query()->where('website_page_id', $page->id)->delete();
        DB::table('website_sections')->insert(array_map(fn (array $s, int $i) => [
            'tenant_id' => $page->tenant_id, 'website_page_id' => $page->id, 'type' => $s['type'], 'position' => $i + 1,
            'is_visible' => $s['is_visible'], 'content' => json_encode($s['content'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ], $sections, array_keys($sections)));
    }
}
