<x-layouts.panel :title="$announcement->exists ? 'Edit announcement' : 'New announcement'">
    <x-page-head :title="$announcement->exists ? 'Edit announcement' : 'New announcement'" :back="route('platform.announcements.index')" back-label="Announcements">
        @if ($announcement->exists)<form method="post" action="{{ route('platform.announcements.destroy', $announcement) }}" data-confirm="Delete this announcement?" data-confirm-text="It disappears for every company at once." data-confirm-button="Delete">@csrf @method('delete')<button class="btn btn-bad">Delete</button></form>@endif</x-page-head>
    <section class="panel" style="max-width:720px"><div class="panel-body">
        <x-form :action="$announcement->exists ? route('platform.announcements.update', $announcement) : route('platform.announcements.store')" :method="$announcement->exists ? 'put' : 'post'">
            <x-field name="title" label="Title" :value="$announcement->title" maxlength="150" /><x-field name="body" type="textarea" label="Message" :value="$announcement->body" rows="5" />
            <x-field name="level" label="Level" :options="\App\Modules\Platform\Models\Announcement::LEVELS" :value="$announcement->level" />
            <div class="row gx-3"><div class="col-sm-6"><x-field name="starts_at" type="datetime-local" label="Show from (UTC)" :value="$announcement->starts_at?->format('Y-m-d\TH:i')" /></div><div class="col-sm-6"><x-field name="ends_at" type="datetime-local" label="Until (UTC)" :value="$announcement->ends_at?->format('Y-m-d\TH:i')" optional /></div></div>
            <button class="btn btn-primary" type="submit">Save announcement</button></x-form></div></section>
</x-layouts.panel>
