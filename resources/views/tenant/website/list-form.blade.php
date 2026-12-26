@php $title = $entry->exists ? $entry->{$about['main']} : __('Add a '.$about['one']); $local = fn ($t) => $t?->setTimezone(\App\Core\Support\LocalTime::timezone())->format('Y-m-d\TH:i'); $chosen = $list === 'banners' && $entry->exists ? $images->firstWhere('id', $entry->image_file_id)?->ulid : null; @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.website.lists.index', $list)" :back-label="__($about['title'])" />
    <section class="panel" style="max-width:760px"><x-form :action="$entry->exists ? route('tenant.website.lists.update', [$list, $entry->ulid]) : route('tenant.website.lists.store', $list)" :method="$entry->exists ? 'put' : 'post'"><div class="panel-body">
        @if ($list === 'banners')
            <x-field name="heading" label="Heading" :value="$entry->heading" maxlength="120" /><x-field name="text" type="textarea" label="Text" :value="$entry->text" maxlength="300" optional />
            <div class="row g-3"><div class="col-sm-6"><x-field name="link_label" label="Button" :value="$entry->link_label" maxlength="60" optional /></div><div class="col-sm-6"><x-field name="link" label="Address of the link" :value="$entry->link" hint="Such as /rates or https://example.com" optional /></div></div>
            <x-field name="image" label="Image" :options="$images->pluck('original_name', 'ulid')" :value="$chosen" placeholder-option="No image" hint="Upload images under Website, Images." optional />
            <div class="row g-3"><div class="col-sm-6"><x-field name="starts_at" type="datetime-local" label="Show from" :value="$local($entry->starts_at)" optional /></div><div class="col-sm-6"><x-field name="ends_at" type="datetime-local" label="Show until" :value="$local($entry->ends_at)" optional /></div></div>
        @elseif ($list === 'testimonials')
            <x-field name="quote" type="textarea" label="Quote" :value="$entry->quote" maxlength="600" /><div class="row g-3"><div class="col-sm-6"><x-field name="author" label="Name" :value="$entry->author" /></div><div class="col-sm-6"><x-field name="role" label="Who they are" :value="$entry->role" hint="Such as Owner of a shoe shop" optional /></div></div>
        @else
            <x-field name="question" label="Question" :value="$entry->question" maxlength="200" /><x-field name="answer" type="textarea" label="Answer" rows="6" :value="$entry->answer" hint="Simple HTML such as <p>, <strong> and <a> is kept." /><x-field name="topic" label="Topic" :value="$entry->topic" hint="Groups questions on the FAQ page." optional />
        @endif
        <div class="row g-3"><div class="col-sm-6"><x-field name="locale" label="Language" :options="array_map(fn ($l) => $l['name'], $site->locales())" :value="$entry->locale" placeholder-option="All languages" optional /></div><div class="col-sm-6"><x-field name="position" type="number" label="Order" min="0" max="999" :value="$entry->position" /></div></div>
        <x-switch name="is_active" label="Show on the website" :checked="$entry->is_active" />
    </div><div class="panel-foot"><button class="btn btn-primary">{{ __('Save') }}</button></div></x-form></section>
</x-layouts.panel>
