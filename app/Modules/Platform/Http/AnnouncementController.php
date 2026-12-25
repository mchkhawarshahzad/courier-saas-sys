<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Platform\Models\Announcement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AnnouncementController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        return view('platform.announcements.index', ['announcements' => Announcement::query()->with('author')->latest('starts_at')->paginate(20)]);
    }

    public function create(): View
    {
        return view('platform.announcements.form', ['announcement' => new Announcement(['level' => 'info', 'starts_at' => now()])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $announcement = Announcement::create([...$this->validated($request), 'created_by' => $request->user('platform')->id]);
        $this->audit->record('announcement.created', "Announced \"{$announcement->title}\"", $announcement);

        return redirect()->route('platform.announcements.index')->with('status', 'Announcement saved.');
    }

    public function edit(Announcement $announcement): View
    {
        return view('platform.announcements.form', compact('announcement'));
    }

    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        $announcement->update($this->validated($request));
        $this->audit->recordChanges('announcement.updated', "Edited the announcement \"{$announcement->title}\"", $announcement);

        return redirect()->route('platform.announcements.index')->with('status', 'Announcement saved.');
    }

    public function destroy(Announcement $announcement): RedirectResponse
    {
        $this->audit->record('announcement.deleted', "Deleted the announcement \"{$announcement->title}\"", $announcement, $announcement->only(['title', 'body']));
        $announcement->delete();

        return redirect()->route('platform.announcements.index')->with('status', 'Announcement deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:2000'],
            'level' => ['required', Rule::in(array_keys(Announcement::LEVELS))],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'after:starts_at'],
        ]);
    }
}
