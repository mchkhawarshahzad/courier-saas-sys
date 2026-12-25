<script setup>
import { computed } from 'vue';

const props = defineProps({
    id: { type: String, required: true }, label: { type: String, required: true }, modelValue: { type: [String, Number, Boolean], default: null },
    error: { type: String, default: '' }, hint: { type: String, default: '' }, optional: Boolean, options: { type: Array, default: null },
    blank: { type: String, default: null }, type: { type: String, default: 'text' }, prepend: { type: String, default: '' }, hideLabel: Boolean, hideOptional: Boolean,
});
defineEmits(['update:modelValue']);
defineOptions({ inheritAttrs: false });
const described = computed(() => [props.hint && `${props.id}-hint`, props.error && `${props.id}-error`].filter(Boolean).join(' ') || null);
const common = computed(() => ({ id: props.id, 'aria-describedby': described.value, 'aria-invalid': props.error ? 'true' : null, required: !props.optional }));
</script>

<template>
    <div class="mb-3">
        <label class="form-label" :class="{ 'visually-hidden': hideLabel }" :for="id">{{ label }}<span v-if="optional && !hideLabel && !hideOptional" class="optional"> ({{ t('optional') }})</span></label>
        <select v-if="options" v-bind="{ ...common, ...$attrs }" class="form-select" :class="{ 'is-invalid': error }" :value="modelValue ?? ''" @change="$emit('update:modelValue', $event.target.value || null)">
            <option v-if="blank !== null" value="">{{ blank }}</option>
            <option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
        <div v-else :class="{ 'input-group': prepend }">
            <span v-if="prepend" class="input-group-text">{{ prepend }}</span>
            <input v-bind="{ ...common, ...$attrs }" class="form-control" :class="{ 'is-invalid': error }" :type="type" :value="modelValue ?? ''" @input="$emit('update:modelValue', $event.target.value || null)">
        </div>
        <div v-if="hint" :id="`${id}-hint`" class="form-text">{{ hint }}</div>
        <div v-if="error" :id="`${id}-error`" class="invalid-feedback">{{ error }}</div>
    </div>
</template>
