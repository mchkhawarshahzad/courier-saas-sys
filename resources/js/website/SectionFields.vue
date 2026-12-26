<script setup>
import Field from '../booking/Field.vue';
import ImageField from './ImageField.vue';
import LinkField from './LinkField.vue';
import RichText from './RichText.vue';
import { t } from '../t';

const props = defineProps({ fields: { type: Object, required: true }, content: { type: Object, required: true }, path: { type: String, required: true }, errors: { type: Object, required: true }, links: { type: Array, required: true }, urls: { type: Object, required: true }, dir: { type: String, required: true } });
const idOf = (name) => `${props.path}.${name}`.replaceAll('.', '-');
const blank = (field) => Object.fromEntries(Object.entries(field.fields).map(([k, f]) => [k, f.type === 'select' ? Object.keys(f.options)[0] : null]));
const add = (name, field) => { (props.content[name] ??= []).push(blank(field)); };
function move(list, i, step) {
    const [item] = list.splice(i, 1);
    list.splice(i + step, 0, item);
}
</script>

<template>
    <template v-for="(field, name) in fields" :key="name">
        <fieldset v-if="field.type === 'items'" class="items">
            <legend>{{ t(field.label) }}</legend>
            <div v-for="(item, i) in content[name]" :key="i" class="item">
                <div class="item-head"><strong>{{ t(field.item) }} {{ i + 1 }}</strong>
                    <button type="button" class="btn btn-icon" :disabled="i === 0" :aria-label="t('Move :what up', { what: `${t(field.item)} ${i + 1}` })" @click="move(content[name], i, -1)"><i class="bi bi-arrow-up" aria-hidden="true"></i></button>
                    <button type="button" class="btn btn-icon" :disabled="i === content[name].length - 1" :aria-label="t('Move :what down', { what: `${t(field.item)} ${i + 1}` })" @click="move(content[name], i, 1)"><i class="bi bi-arrow-down" aria-hidden="true"></i></button>
                    <button type="button" class="btn btn-icon" :aria-label="t('Remove :what', { what: `${t(field.item)} ${i + 1}` })" @click="content[name].splice(i, 1)"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
                <SectionFields :fields="item.source && item.source !== 'typed' ? Object.fromEntries(Object.entries(field.fields).filter(([k]) => k !== 'value')) : field.fields" :content="item" :path="`${path}.${name}.${i}`" :errors="errors" :links="links" :urls="urls" :dir="dir" />
            </div>
            <button v-if="(content[name]?.length ?? 0) < field.max" type="button" class="btn btn-sm btn-plain" @click="add(name, field)"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ t('Add: :what', { what: t(field.item) }) }}</button>
        </fieldset>
        <RichText v-else-if="field.type === 'rich'" :id="idOf(name)" v-model="content[name]" :label="t(field.label)" :error="errors[`${path}.${name}`]" :dir="dir" />
        <ImageField v-else-if="field.type === 'image'" :id="idOf(name)" v-model="content[name]" :label="t(field.label)" :urls="urls" :error="errors[`${path}.${name}`]" />
        <LinkField v-else-if="field.type === 'link'" :id="idOf(name)" v-model="content[name]" :label="t(field.label)" :links="links" :error="errors[`${path}.${name}`]" />
        <div v-else-if="field.type === 'lines' || field.type === 'html'" class="mb-3">
            <label class="form-label" :for="idOf(name)">{{ t(field.label) }}</label>
            <textarea :id="idOf(name)" v-model="content[name]" class="form-control" :class="{ 'is-invalid': errors[`${path}.${name}`], mono: field.type === 'html' }" :rows="field.type === 'html' ? 10 : 3" :dir="field.type === 'html' ? 'ltr' : dir" :maxlength="field.max"></textarea>
            <div v-if="errors[`${path}.${name}`]" class="invalid-feedback">{{ errors[`${path}.${name}`] }}</div>
        </div>
        <Field v-else :id="idOf(name)" v-model="content[name]" :label="t(field.label)" :optional="!field.required && field.type !== 'select'" :options="field.type === 'select' ? Object.entries(field.options).map(([value, label]) => ({ value, label: t(label) })) : null" :maxlength="field.max" :error="errors[`${path}.${name}`]" />
    </template>
</template>
