<script setup>
import { onMounted, ref } from 'vue';
import { t } from '../t';

const props = defineProps({ id: { type: String, required: true }, label: { type: String, required: true }, modelValue: { type: String, default: '' }, error: { type: String, default: '' }, dir: { type: String, default: 'ltr' } });
const emit = defineEmits(['update:modelValue']);
const box = ref(null);
const linking = ref(false);
const address = ref('');
let kept = null;

// Filled once: writing it again on every key would move the cursor.
onMounted(() => { box.value.innerHTML = props.modelValue ?? ''; document.execCommand('defaultParagraphSeparator', false, 'p'); });
const changed = () => emit('update:modelValue', box.value.innerHTML);
function run(command, value = null) {
    box.value.focus();
    document.execCommand(command, false, value);
    changed();
}
function paste(e) {
    e.preventDefault();
    document.execCommand('insertText', false, e.clipboardData.getData('text/plain'));
}
function openLink() {
    const selection = getSelection();
    kept = selection.rangeCount && box.value.contains(selection.anchorNode) ? selection.getRangeAt(0).cloneRange() : null;
    linking.value = !linking.value;
}
function addLink() {
    linking.value = false;
    box.value.focus();
    if (kept) { getSelection().removeAllRanges(); getSelection().addRange(kept); }
    if (address.value) document.execCommand('createLink', false, address.value);
    address.value = '';
    changed();
}
const tools = [['bold', null, 'type-bold', 'Bold'], ['italic', null, 'type-italic', 'Italic'], ['formatBlock', 'h2', 'type-h2', 'Heading'], ['formatBlock', 'h3', 'type-h3', 'Small heading'], ['formatBlock', 'p', 'paragraph', 'Paragraph'], ['insertUnorderedList', null, 'list-ul', 'List'], ['insertOrderedList', null, 'list-ol', 'Numbered list']];
</script>

<template>
    <div class="mb-3">
        <span :id="`${id}-label`" class="form-label d-block">{{ label }}</span>
        <div class="rich" :class="{ 'is-invalid': error }">
            <div class="rich-tools" role="toolbar" :aria-label="t('Formatting')">
                <button v-for="[command, value, icon, name] in tools" :key="name" type="button" class="btn btn-icon" :aria-label="t(name)" :title="t(name)" @mousedown.prevent @click="run(command, value)"><i :class="`bi bi-${icon}`" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-icon" :aria-label="t('Link')" :title="t('Link')" :aria-expanded="linking" @mousedown.prevent @click="openLink"><i class="bi bi-link-45deg" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-icon" :aria-label="t('Remove link')" :title="t('Remove link')" @mousedown.prevent @click="run('unlink')"><i class="bi bi-eraser" aria-hidden="true"></i></button>
            </div>
            <div v-if="linking" class="rich-link"><input v-model="address" class="form-control" :aria-label="t('Address of the link')" placeholder="https://" @keydown.enter.prevent="addLink"><button type="button" class="btn btn-plain" @click="addLink">{{ t('Add link') }}</button></div>
            <div :id="id" ref="box" class="rich-text" contenteditable="true" role="textbox" aria-multiline="true" :aria-labelledby="`${id}-label`" :dir="dir" @input="changed" @paste="paste"></div>
        </div>
        <div v-if="error" class="invalid-feedback d-block">{{ error }}</div>
    </div>
</template>
