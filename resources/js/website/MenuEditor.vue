<script setup>
import { nextTick, ref } from 'vue';
import Field from '../booking/Field.vue';
import LinkField from './LinkField.vue';
import { firstErrors, send, t } from '../t';

const props = defineProps({ places: Array, links: Array, url: String, locale: String, dir: String });
const menus = ref(props.places.map((p) => ({ ...p, items: p.items.map((i) => ({ label: i.label, link: i.link ?? null, children: (i.children ?? []).map((c) => ({ ...c })) })) })));
const errors = ref({});
const note = ref({ text: '', bad: false });
const saving = ref(false);
const box = ref(null);

function move(list, i, step) {
    const [item] = list.splice(i, 1);
    list.splice(i + step, 0, item);
}
async function save() {
    if (saving.value) return;
    saving.value = true;
    errors.value = {};
    try {
        const response = await send(props.url, { locale: props.locale, menus: Object.fromEntries(menus.value.map((m) => [m.key, m.items])) }, { method: 'PUT' });
        const body = await response.json();
        errors.value = firstErrors(body);
        note.value = { text: response.ok ? body.message : body.errors ? t('Some fields need attention.') : body.message, bad: !response.ok };
    } catch { note.value = { text: t('No answer from the server. Check your connection.'), bad: true }; }
    saving.value = false;
    await nextTick();
    if (note.value.bad) (document.querySelector('#menu-editor .is-invalid') ?? box.value)?.focus();
}
</script>

<template>
    <form novalidate class="stack" @submit.prevent="save">
        <section v-for="menu in menus" :key="menu.key" class="panel">
            <div class="panel-head"><h2>{{ menu.label }}</h2></div>
            <ul class="sections">
                <li v-for="(item, i) in menu.items" :key="i" class="menu-item">
                    <div class="menu-row">
                        <Field :id="`${menu.key}-${i}-label`" v-model="item.label" :label="t('Text')" maxlength="60" :dir="dir" :error="errors[`menus.${menu.key}.${i}.label`]" />
                        <LinkField :id="`${menu.key}-${i}-link`" v-model="item.link" :label="t('Goes to')" :links="links" :none="item.children.length ? t('Only opens the list') : ''" :error="errors[`menus.${menu.key}.${i}.link`]" />
                        <div class="menu-tools"><button type="button" class="btn btn-icon" :disabled="i === 0" :aria-label="t('Move :what up', { what: item.label ?? '' })" @click="move(menu.items, i, -1)"><i class="bi bi-arrow-up" aria-hidden="true"></i></button><button type="button" class="btn btn-icon" :disabled="i === menu.items.length - 1" :aria-label="t('Move :what down', { what: item.label ?? '' })" @click="move(menu.items, i, 1)"><i class="bi bi-arrow-down" aria-hidden="true"></i></button><button type="button" class="btn btn-icon" :aria-label="t('Remove :what', { what: item.label ?? '' })" @click="menu.items.splice(i, 1)"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
                    </div>
                    <div v-for="(child, c) in item.children" :key="c" class="menu-row child">
                        <Field :id="`${menu.key}-${i}-${c}-label`" v-model="child.label" :label="t('Text')" maxlength="60" :dir="dir" :error="errors[`menus.${menu.key}.${i}.children.${c}.label`]" />
                        <LinkField :id="`${menu.key}-${i}-${c}-link`" v-model="child.link" :label="t('Goes to')" :links="links" :error="errors[`menus.${menu.key}.${i}.children.${c}.link`]" />
                        <div class="menu-tools"><button type="button" class="btn btn-icon" :disabled="c === 0" :aria-label="t('Move :what up', { what: child.label ?? '' })" @click="move(item.children, c, -1)"><i class="bi bi-arrow-up" aria-hidden="true"></i></button><button type="button" class="btn btn-icon" :disabled="c === item.children.length - 1" :aria-label="t('Move :what down', { what: child.label ?? '' })" @click="move(item.children, c, 1)"><i class="bi bi-arrow-down" aria-hidden="true"></i></button><button type="button" class="btn btn-icon" :aria-label="t('Remove :what', { what: child.label ?? '' })" @click="item.children.splice(c, 1)"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
                    </div>
                    <button v-if="menu.nested && item.children.length < 12" type="button" class="btn btn-sm btn-plain child" @click="item.children.push({ label: null, link: null })"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ t('Add an entry below :what', { what: item.label || '…' }) }}</button>
                </li>
            </ul>
            <div class="panel-foot"><button v-if="menu.items.length < 8" type="button" class="btn btn-plain" @click="menu.items.push({ label: null, link: null, children: [] })"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ t('Add an entry') }}</button></div>
        </section>
        <div class="d-flex flex-wrap gap-3 align-items-center"><button class="btn btn-primary" type="submit" :aria-disabled="saving"><span v-if="saving" class="spinner-border" aria-hidden="true"></span>{{ t('Save menus') }}</button><div ref="box" tabindex="-1" aria-live="polite" :class="note.bad ? 'text-bad' : 'text-good'">{{ note.text }}</div></div>
    </form>
</template>
