<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import Field from '../booking/Field.vue';
import SectionFields from './SectionFields.vue';
import { firstErrors, send, t } from '../t';

const props = defineProps({ page: Object, sections: Array, catalogue: Object, links: Array, locked: Boolean, urls: Object, dir: String, lang: String, company: String, address: String });
let count = 0;
const withKey = (section) => ({ ...section, key: count++, open: false });
const page = reactive({ ...props.page });
const sections = ref(props.sections.map(withKey));
const picking = ref(false);
const errors = ref({});
const note = ref({ text: '', bad: false });
const saving = ref(false);
const box = ref(null);
const named = (text) => (text ?? '').replaceAll('{company}', props.company);
const state = () => JSON.stringify([page.title, page.slug, page.intro, page.seo_title, page.seo_description, page.status, sections.value.map(({ type, is_visible, content }) => ({ type, is_visible, content }))]);
const saved = ref(state());
const dirty = computed(() => state() !== saved.value);

const summary = (s) => s.content.heading || s.content.items?.map((i) => i.title || i.label).filter(Boolean).join(', ') || (s.content.body ?? '').replace(/<[^>]+>/g, ' ').trim().slice(0, 80);
function move(i, step) {
    const [section] = sections.value.splice(i, 1);
    sections.value.splice(i + step, 0, section);
    nextTick(() => document.getElementById(`${step < 0 ? 'up' : 'down'}-${section.key}`)?.focus());
}
async function add(type) {
    const content = Object.fromEntries(Object.entries(props.catalogue[type].fields).map(([k, f]) => [k, f.type === 'items' ? [] : f.type === 'select' ? Object.keys(f.options)[0] : null]));
    const section = { ...withKey({ type, is_visible: true, content }), open: true };
    sections.value.push(section);
    picking.value = false;
    await nextTick();
    document.getElementById(`section-${section.key}`)?.scrollIntoView({ block: 'center' });
    document.getElementById(`toggle-${section.key}`)?.focus({ preventScroll: true });
}
const problems = (i) => Object.keys(errors.value).some((k) => k === `sections.${i}` || k.startsWith(`sections.${i}.`));
async function save() {
    if (saving.value) return;
    saving.value = true;
    errors.value = {};
    note.value = { text: '', bad: false };
    const sent = state();
    try {
        const response = await send(props.urls.save, { ...page, sections: sections.value.map(({ type, is_visible, content }) => ({ type, is_visible, content })) }, { method: 'PUT' });
        const body = await response.json();
        if (response.ok) {
            page.version = body.version;
            saved.value = sent;
            note.value = { text: body.message, bad: false };
        } else {
            errors.value = firstErrors(body);
            sections.value.forEach((s, i) => { if (problems(i)) s.open = true; });
            note.value = { text: response.status === 419 ? t('Your session has ended. Open the page again to sign in.') : body.errors ? t('Some fields need attention.') : body.message, bad: true };
        }
    } catch { note.value = { text: t('No answer from the server. Check your connection.'), bad: true }; }
    saving.value = false;
    await nextTick();
    if (note.value.bad) (document.querySelector('#page-builder .is-invalid') ?? box.value)?.focus();
}
const warn = (e) => { if (dirty.value) e.preventDefault(); };
const keys = (e) => { if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); save(); } };
onMounted(() => { addEventListener('beforeunload', warn); addEventListener('keydown', keys); });
onBeforeUnmount(() => { removeEventListener('beforeunload', warn); removeEventListener('keydown', keys); });
</script>

<template>
    <form novalidate class="split" @submit.prevent="save">
        <div class="stack">
            <section class="panel"><div class="panel-body pb-1">
                <Field id="title" v-model="page.title" :label="t('Page title')" maxlength="120" :dir="dir" :error="errors.title" />
                <Field v-if="!page.kind" id="slug" v-model="page.slug" :label="t('Address')" prepend="/" maxlength="80" :hint="t('Small letters, digits and hyphens.')" :error="errors.slug" />
                <div v-if="page.kind !== 'home'" class="mb-3"><label class="form-label" for="intro">{{ t('Introduction under the title') }} <span class="optional">({{ t('optional') }})</span></label><textarea id="intro" v-model="page.intro" class="form-control" rows="2" maxlength="500" :dir="dir"></textarea></div>
            </div></section>
            <section class="panel">
                <div class="panel-head"><h2>{{ t('Sections') }}</h2></div>
                <p v-if="!sections.length" class="panel-body soft m-0">{{ t('No sections yet. Add the first one below.') }}</p>
                <ol class="sections">
                    <li v-for="(s, i) in sections" :id="`section-${s.key}`" :key="s.key" :class="{ off: !s.is_visible, bad: problems(i) }">
                        <div class="section-head">
                            <button :id="`toggle-${s.key}`" type="button" class="section-toggle" :aria-expanded="s.open" @click="s.open = !s.open"><i :class="`bi bi-${catalogue[s.type].icon}`" aria-hidden="true"></i><span><strong>{{ t(catalogue[s.type].label) }}</strong><span class="soft">{{ s.is_visible ? summary(s) : t('Hidden') }}</span></span><i class="bi" :class="s.open ? 'bi-chevron-up' : 'bi-chevron-down'" aria-hidden="true"></i></button>
                            <button :id="`up-${s.key}`" type="button" class="btn btn-icon" :disabled="i === 0" :aria-label="t('Move :what up', { what: t(catalogue[s.type].label) })" @click="move(i, -1)"><i class="bi bi-arrow-up" aria-hidden="true"></i></button>
                            <button :id="`down-${s.key}`" type="button" class="btn btn-icon" :disabled="i === sections.length - 1" :aria-label="t('Move :what down', { what: t(catalogue[s.type].label) })" @click="move(i, 1)"><i class="bi bi-arrow-down" aria-hidden="true"></i></button>
                        </div>
                        <div v-if="s.open" class="section-body">
                            <p class="soft">{{ t(catalogue[s.type].help) }}</p>
                            <SectionFields :fields="catalogue[s.type].fields" :content="s.content" :path="`sections.${i}`" :errors="errors" :links="links" :urls="urls" :dir="dir" />
                            <div class="d-flex flex-wrap gap-3 align-items-center"><div class="form-check form-switch m-0"><input :id="`visible-${s.key}`" v-model="s.is_visible" class="form-check-input" type="checkbox" role="switch"><label class="form-check-label" :for="`visible-${s.key}`">{{ t('Show this section') }}</label></div><button type="button" class="btn btn-sm btn-bad ms-auto" @click="sections.splice(i, 1)">{{ t('Remove section') }}</button></div>
                        </div>
                    </li>
                </ol>
                <div class="panel-foot d-block">
                    <button type="button" class="btn btn-plain" :aria-expanded="picking" @click="picking = !picking"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ t('Add a section') }}</button>
                    <div v-if="picking" class="section-picker"><button v-for="(c, type) in catalogue" :key="type" type="button" @click="add(type)"><i :class="`bi bi-${c.icon}`" aria-hidden="true"></i><span><strong>{{ t(c.label) }}</strong><span class="soft">{{ t(c.help) }}</span></span></button></div>
                </div>
            </section>
        </div>
        <div class="stack side-stack">
            <section class="panel sticky-save"><div class="panel-body">
                <Field v-if="!locked" id="status" v-model="page.status" :label="t('Status')" :options="[{ value: 'published', label: t('Published') }, { value: 'draft', label: t('Draft') }]" :error="errors.status" />
                <p v-else class="soft">{{ t('This page is always published. To hide it, switch its service off in the website settings.') }}</p>
                <div ref="box" tabindex="-1" aria-live="polite"><p v-if="note.text" class="m-0" :class="note.bad ? 'text-bad' : 'text-good'">{{ note.text }}</p><p v-else-if="dirty" class="soft m-0">{{ t('Not saved yet.') }}</p></div>
            </div><div class="panel-foot"><button class="btn btn-primary" type="submit" :aria-disabled="saving"><span v-if="saving" class="spinner-border" aria-hidden="true"></span>{{ t('Save page') }}</button><a class="btn btn-plain" :href="urls.preview" target="_blank">{{ dirty ? t('Preview last saved') : t('Preview') }}</a></div></section>
            <section class="panel"><div class="panel-head"><h2>{{ t('Search engines') }}</h2></div><div class="panel-body pb-1">
                <Field id="seo-title" v-model="page.seo_title" :label="t('Title in search results')" optional maxlength="120" :dir="dir" :error="errors.seo_title" />
                <div class="mb-3"><label class="form-label" for="seo-description">{{ t('Description') }} <span class="optional">({{ t('optional') }})</span></label><textarea id="seo-description" v-model="page.seo_description" class="form-control" rows="3" maxlength="300" :dir="dir"></textarea><div class="form-text num">{{ (page.seo_description ?? '').length }} / 160</div></div>
                <div class="result mb-3" :dir="dir" :lang="lang"><div class="soft small" dir="ltr">{{ address }}</div><strong>{{ named(page.seo_title || page.title) }} · {{ company }}</strong><div class="small">{{ named(page.seo_description) }}</div></div>
            </div></section>
        </div>
    </form>
</template>
