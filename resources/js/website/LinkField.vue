<script setup>
import { computed, ref, watch } from 'vue';
import Field from '../booking/Field.vue';
import { t } from '../t';

const props = defineProps({ id: { type: String, required: true }, label: { type: String, required: true }, modelValue: { type: String, default: null }, links: { type: Array, required: true }, error: { type: String, default: '' }, none: { type: String, default: '' } });
const emit = defineEmits(['update:modelValue']);
const isPage = (link) => props.links.some((l) => l.value === link);
const own = ref(Boolean(props.modelValue) && !isPage(props.modelValue));
watch(() => props.modelValue, (link) => { if (link) own.value = !isPage(link); });
const options = computed(() => [...props.links, { value: 'own', label: t('Another address') }]);
function choose(value) {
    own.value = value === 'own';
    emit('update:modelValue', own.value ? '' : value);
}
</script>

<template>
    <div>
        <Field :id="id" :model-value="own ? 'own' : modelValue" :label="label" :blank="none || t('No link')" :options="options" :error="own ? '' : error" @update:model-value="choose" />
        <Field v-if="own" :id="`${id}-address`" :model-value="modelValue" :label="t('Address of the link')" placeholder="https://" :error="error" @update:model-value="$emit('update:modelValue', $event ?? '')" />
    </div>
</template>
