<script setup>
import { nextTick, reactive, ref } from 'vue';
import { firstErrors, load, send, t } from '../t';
import Field from './Field.vue';

const props = defineProps({
    operationId: String, urls: Object, currency: String, services: Array, payments: Object, places: Array, countries: Array, windows: Array, today: String,
    max: Number, country: String, initial: Object,
});
const empty = () => ({ name: null, phone: null, line1: null, city: null, postal_code: null, country: props.country, weight: null, contents: null, cod_amount: null, order_ref: null });
const shared = reactive({ address: props.initial.address ?? props.places[0]?.value ?? null, service: props.initial.service ?? props.services.at(-1)?.value ?? null, payment_method: props.initial.payment_method, pickup_date: null, pickup_window: null });
const rows = ref([empty(), empty(), empty()]);
const columns = [['name', 'Name'], ['phone', 'Phone'], ['line1', 'Address'], ['city', 'City'], ['postal_code', 'Postcode'], ['country', 'Country'], ['weight', 'Weight, kg'], ['contents', 'Contents'], ['cod_amount', 'Cash on delivery'], ['order_ref', 'Order reference']];
const optional = ['postal_code', 'contents', 'cod_amount', 'order_ref'];
const errors = ref({});
const problem = ref('');
const sending = ref(false);
const note = ref(null);
const isEmpty = (row) => columns.every(([key]) => key === 'country' || !row[key]);

async function add() {
    rows.value.push(empty());
    await nextTick();
    document.getElementById(`row-${rows.value.length - 1}-name`)?.focus();
}
function remove(i) {
    rows.value.splice(i, 1);
    errors.value = {};
    if (!rows.value.length) rows.value.push(empty());
}

// Cells copied from a spreadsheet land in the grid from the field they are pasted into.
function paste(e, row, column) {
    const text = e.clipboardData.getData('text/plain').replace(/\r/g, '').replace(/\n$/, '');
    if (!/[\t\n]/.test(text)) return;
    e.preventDefault();
    text.split('\n').slice(0, props.max - row).forEach((line, r) => {
        rows.value[row + r] ??= empty();
        line.split('\t').slice(0, columns.length - column).forEach((cell, c) => {
            const [key] = columns[column + c];
            rows.value[row + r][key] = key === 'country' ? (props.countries.find((o) => [o.value, o.label.toLowerCase()].includes(cell.trim().length === 2 ? cell.trim().toUpperCase() : cell.trim().toLowerCase()))?.value ?? props.country) : (cell.trim() || null);
        });
    });
}
async function fillFromBook() {
    const response = await load(props.urls.recipients);
    if (!response.ok) return;
    const known = (await response.json()).map((a) => a.contact);
    rows.value.forEach((row) => {
        const match = row.name && !row.line1 && known.find((c) => c.name.toLowerCase() === row.name.trim().toLowerCase());
        if (match) Object.assign(row, { phone: match.phone, line1: match.line1, city: match.city, postal_code: match.postal_code, country: match.country });
    });
}
async function submit() {
    if (sending.value) return;
    rows.value = rows.value.filter((row) => !isEmpty(row));
    if (!rows.value.length) rows.value.push(empty());
    sending.value = true;
    problem.value = '';
    errors.value = {};
    try {
        const response = await send(props.urls.store, { ...shared, operation_id: props.operationId, rows: rows.value });
        const body = await response.json();
        if (response.ok) { window.location.assign(body.url); return; }
        errors.value = firstErrors(body);
        problem.value = response.status === 419 ? t('Your session has ended. Open the page again to sign in.') : body.message;
    } catch {
        problem.value = t('No answer from the server. Check your connection and press the button again; nothing is booked twice.');
    }
    sending.value = false;
    await nextTick();
    (document.querySelector('#bulk .is-invalid') ?? note.value)?.focus();
}
</script>

<template>
    <form novalidate @submit.prevent="submit">
        <section class="panel mb-3"><div class="panel-body pb-1"><div class="bulk-shared">
            <Field id="address" v-model="shared.address" :label="t('Collect from')" :options="places" :error="errors.address" />
            <Field id="service" v-model="shared.service" :label="t('Service')" :options="services" :error="errors.service" />
            <Field id="payment" v-model="shared.payment_method" :label="t('Charges are')" :options="Object.entries(payments).map(([value, label]) => ({ value, label }))" :error="errors.payment_method" />
            <Field id="pickup-date" v-model="shared.pickup_date" type="date" :label="t('Pickup date')" optional :min="today" :error="errors.pickup_date" />
            <Field id="pickup-window" v-model="shared.pickup_window" :label="t('Pickup time')" optional :blank="t('Any time')" :options="windows.map((w) => ({ value: w, label: w }))" :error="errors.pickup_window" />
        </div></div></section>
        <section class="panel">
            <div class="panel-head"><h2>{{ t('Parcels') }}</h2><span class="soft num">{{ rows.length }} / {{ max }}</span></div>
            <p class="panel-body pb-0 m-0 soft">{{ t('One row for each parcel. You can paste cells from a spreadsheet into the first field.') }}</p>
            <div class="bulk-grid" tabindex="0" role="region" :aria-label="t('Parcels')">
                <table><thead><tr><th scope="col">#</th><th v-for="[key, label] in columns" :key="key" scope="col" :class="`c-${key}`">{{ t(label) }}<span v-if="key === 'cod_amount'" class="soft">&nbsp;{{ currency }}</span></th><th scope="col"><span class="visually-hidden">{{ t('Remove') }}</span></th></tr></thead>
                    <tbody v-for="(row, i) in rows" :key="i"><tr>
                        <th scope="row" class="num">{{ i + 1 }}</th>
                        <td v-for="([key, label], c) in columns" :key="key" @paste="paste($event, i, c)">
                            <select v-if="key === 'country'" :id="`row-${i}-${key}`" v-model="row[key]" class="form-select" :class="{ 'is-invalid': errors[`rows.${i}.${key}`] }" :aria-label="`${t(label)}, ${i + 1}`"><option v-for="o in countries" :key="o.value" :value="o.value">{{ o.label }}</option></select>
                            <input v-else :id="`row-${i}-${key}`" v-model="row[key]" class="form-control" :class="{ 'is-invalid': errors[`rows.${i}.${key}`] }" :inputmode="['weight', 'cod_amount'].includes(key) ? 'decimal' : key === 'phone' ? 'tel' : null" :aria-label="`${t(label)}, ${i + 1}`" :required="!optional.includes(key)" :aria-describedby="errors[`rows.${i}.${key}`] ? `row-${i}-problem` : null" autocomplete="off">
                        </td>
                        <td><button type="button" class="btn btn-icon" :aria-label="t('Remove row :n', { n: i + 1 })" @click="remove(i)"><i class="bi bi-trash" aria-hidden="true"></i></button></td>
                    </tr>
                    <tr v-if="columns.some(([key]) => errors[`rows.${i}.${key}`])" class="problem"><td></td><td :id="`row-${i}-problem`" :colspan="columns.length + 1"><span v-for="[key] in columns.filter(([k]) => errors[`rows.${i}.${k}`])" :key="key">{{ errors[`rows.${i}.${key}`] }} </span></td></tr></tbody>
                </table>
            </div>
            <div class="panel-foot">
                <button type="button" class="btn btn-plain" :disabled="rows.length >= max" @click="add"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ t('Add a row') }}</button>
                <button type="button" class="btn btn-plain" @click="fillFromBook">{{ t('Complete known names from the address book') }}</button>
                <button class="btn btn-primary ms-auto" type="submit" :aria-disabled="sending"><span v-if="sending" class="spinner-border" aria-hidden="true"></span>{{ t('Book all') }}</button>
                <div v-if="problem" ref="note" class="notice bad w-100" role="alert" tabindex="-1"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><p>{{ problem }}</p></div>
            </div>
        </section>
    </form>
</template>
