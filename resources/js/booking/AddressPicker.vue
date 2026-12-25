<script setup>
import { ref } from 'vue';
import { load } from '../t';

const props = defineProps({ url: { type: String, required: true }, id: { type: String, default: 'recipient-search' } });
const emit = defineEmits(['choose']);
const term = ref('');
const found = ref(null);
let timer;
let running;

function search() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        running?.abort();
        running = new AbortController();
        try {
            const response = await load(`${props.url}?q=${encodeURIComponent(term.value)}`, running.signal);
            if (response.ok) found.value = await response.json();
        } catch { /* a newer search took over, or there is no connection: the form still works by hand */ }
    }, 200);
}
function choose(address) {
    emit('choose', address.contact);
    found.value = null;
    term.value = '';
}
function leave(e) {
    if (!e.currentTarget.contains(e.relatedTarget)) found.value = null;
}
</script>

<template>
    <div class="picker mb-3" @focusout="leave" @keydown.esc="found = null">
        <label class="form-label" :for="id">{{ t('Fill in from the address book') }}</label>
        <input :id="id" v-model="term" class="form-control" type="search" autocomplete="off" :placeholder="t('Name, company, phone or city')" @focus="search" @input="search">
        <div aria-live="polite">
            <ul v-if="found?.length" class="picker-list">
                <li v-for="a in found" :key="a.value"><button type="button" @click="choose(a)"><strong>{{ a.label }}</strong><span class="soft">{{ a.hint }}</span></button></li>
            </ul>
            <p v-else-if="found" class="form-text m-0">{{ term ? t('No address matches.') : t('Your address book is empty.') }}</p>
        </div>
    </div>
</template>
