<script setup>
import { ref } from 'vue';
import { firstErrors, load, send, t } from '../t';

const props = defineProps({ id: { type: String, required: true }, label: { type: String, required: true }, modelValue: { type: String, default: null }, urls: { type: Object, required: true }, error: { type: String, default: '' } });
const emit = defineEmits(['update:modelValue']);
const dialog = ref(null);
const files = ref([]);
const next = ref(null);
const problem = ref('');
const busy = ref(false);

async function read(url, more = false) {
    const response = await load(url);
    if (!response.ok) { problem.value = t('The images could not be loaded.'); return; }
    const body = await response.json();
    files.value = more ? [...files.value, ...body.files] : body.files;
    next.value = body.next;
}
function open() {
    problem.value = '';
    dialog.value.showModal();
    read(props.urls.media);
}
function choose(file) {
    emit('update:modelValue', file.id);
    dialog.value.close();
}
async function upload(e) {
    const [file] = e.target.files;
    e.target.value = '';
    if (!file) return;
    busy.value = true;
    problem.value = '';
    const form = new FormData();
    form.append('file', file);
    try {
        const response = await send(props.urls.upload, form);
        const body = await response.json();
        if (response.ok) choose(body);
        else problem.value = firstErrors(body).file ?? body.message;
    } catch { problem.value = t('No answer from the server. Check your connection.'); }
    busy.value = false;
}
</script>

<template>
    <div class="mb-3">
        <span class="form-label d-block">{{ label }}</span>
        <div class="image-field"><img v-if="modelValue" :src="`/media/${modelValue}`" :alt="t('Chosen image')"><button :id="id" type="button" class="btn btn-plain" @click="open">{{ modelValue ? t('Change image') : t('Choose image') }}</button><button v-if="modelValue" type="button" class="btn btn-plain" @click="$emit('update:modelValue', null)">{{ t('Remove') }}</button></div>
        <div v-if="error" class="invalid-feedback d-block">{{ error }}</div>
        <dialog ref="dialog" class="media-dialog" :aria-label="t('Images')">
            <div class="d-flex align-items-center gap-2 mb-3"><h2 class="m-0 me-auto">{{ t('Images') }}</h2><label class="btn btn-primary" :class="{ disabled: busy }">{{ t('Upload') }}<input class="visually-hidden" type="file" accept=".jpg,.jpeg,.png,.webp" @change="upload"></label><button type="button" class="btn btn-plain" @click="dialog.close()">{{ t('Close') }}</button></div>
            <div v-if="problem" class="notice bad mb-3" role="alert"><p>{{ problem }}</p></div>
            <p v-if="!files.length" class="soft">{{ t('No images yet. JPG, PNG or WebP, up to 4 MB.') }}</p>
            <div class="media-grid"><button v-for="f in files" :key="f.id" type="button" @click="choose(f)"><img :src="f.url" alt="" loading="lazy"><span>{{ f.name }}</span></button></div>
            <button v-if="next" type="button" class="btn btn-plain mt-3" @click="read(next, true)">{{ t('Show more') }}</button>
        </dialog>
    </div>
</template>
