<?php

namespace App\Modules\Website\Http\Admin;

use App\Core\Audit\AuditLogger;
use App\Modules\Website\Models\SiteEntry;
use App\Modules\Website\Site;
use App\Modules\Website\SiteLists;
use App\Tenancy\Files\StoredFile;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Banners, testimonials and questions. */
class WebsiteListController
{
    public function __construct(private readonly AuditLogger $audit, private readonly Site $site) {}

    public function index(string $list): View
    {
        return view('tenant.website.list', ['list' => $list, 'about' => SiteLists::all()[$list], 'site' => $this->site, 'entries' => $this->model($list)::query()->orderBy('position')->orderBy('id')->paginate(50)]);
    }

    public function create(string $list): View
    {
        $model = $this->model($list);

        return $this->form($list, new $model(['is_active' => true, 'position' => (int) $model::query()->max('position') + 1]));
    }

    public function store(Request $request, string $list): RedirectResponse
    {
        $entry = $this->model($list)::create(SiteLists::columns($list, $request->validate(SiteLists::rules($list))));

        return $this->saved($list, $entry, 'added');
    }

    public function edit(string $list, string $entry): View
    {
        return $this->form($list, $this->find($list, $entry));
    }

    public function update(Request $request, string $list, string $entry): RedirectResponse
    {
        $found = $this->find($list, $entry);
        $found->update(SiteLists::columns($list, $request->validate(SiteLists::rules($list))));

        return $this->saved($list, $found, 'changed');
    }

    public function destroy(string $list, string $entry): RedirectResponse
    {
        $found = $this->find($list, $entry);
        $found->delete();

        return $this->saved($list, $found, 'deleted');
    }

    private function saved(string $list, SiteEntry $entry, string $what): RedirectResponse
    {
        $about = SiteLists::all()[$list];
        $this->audit->record("website.{$about['one']}_{$what}", ucfirst($what)." a website {$about['one']}: ".$entry->getAttribute($about['main']), $entry);

        return redirect()->route('tenant.website.lists.index', $list)->with('status', $what === 'deleted' ? __('Deleted.') : __('Saved.'));
    }

    private function form(string $list, SiteEntry $entry): View
    {
        return view('tenant.website.list-form', ['list' => $list, 'about' => SiteLists::all()[$list], 'entry' => $entry, 'site' => $this->site, 'images' => $list === 'banners' ? StoredFile::query()->where('kind', 'website')->latest('id')->limit(200)->get() : collect()]);
    }

    private function find(string $list, string $ulid): SiteEntry
    {
        return $this->model($list)::query()->where('ulid', $ulid)->firstOrFail();
    }

    /** @return class-string<SiteEntry> */
    private function model(string $list): string
    {
        return SiteLists::all()[$list]['model'];
    }
}
