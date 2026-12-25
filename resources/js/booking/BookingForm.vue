<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import ContactPanel from './ContactPanel.vue';
import Field from './Field.vue';

const props = defineProps({
    counter: Boolean, operationId: String, urls: Object, currency: String, mayPrice: Boolean, countries: Array, services: Array, categories: Array,
    origins: Array, branches: Array, merchants: Array, payments: Object, windows: Array, today: String, initial: Object,
});

const form = reactive({
    merchant: null, order_ref: null, category: null, cod_amount: null, declared_value: null, insured: false, discount: null, freight: null,
    instructions: null, pickup_date: null, pickup_window: null, ...props.initial,
});
if (!props.services.some((s) => s.value === form.service)) form.service = props.services.at(-1)?.value ?? null;
if (!props.origins.some((o) => o.value === form.origin_branch)) form.origin_branch = props.origins[0]?.value ?? null;

const errors = ref({});
const problem = ref('');
const sending = ref(false);
const quote = ref(null);
const quoteProblem = ref('');
const suggested = ref(null);
const summary = ref(null);

const merchant = computed(() => props.merchants.find((m) => m.value === form.merchant));
const paymentOptions = computed(() => Object.entries(props.payments)
    .filter(([key]) => key !== 'account' || merchant.value?.account).map(([value, label]) => ({ value, label })));
const branchName = computed(() => props.branches.find((b) => b.value === suggested.value)?.label);

watch(() => form.merchant, () => {
    if (merchant.value) Object.assign(form.sender, merchant.value.sender);
    if (merchant.value?.account) form.payment_method = 'account';
    else if (form.payment_method === 'account') form.payment_method = 'sender_cash';
});

const emptyPiece = () => ({ weight: null, length: null, width: null, height: null, contents: null });
async function addPiece() {
    form.pieces.push(emptyPiece());
    await nextTick();
    document.getElementById(`piece-${form.pieces.length - 1}-weight`)?.focus();
}
const copyPiece = (i) => form.pieces.splice(i + 1, 0, { ...form.pieces[i] });
const removePiece = (i) => form.pieces.splice(i, 1);

const post = (url, body, signal) => fetch(url, {
    method: 'POST', signal, body: JSON.stringify(body),
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') },
});

// The price follows the form. Only the newest answer counts.
let timer;
let running;
const priced = computed(() => ({
    service: form.service, sender: { country: form.sender.country }, receiver: { country: form.receiver.country, city: form.receiver.city, postal_code: form.receiver.postal_code },
    pieces: form.pieces, cod_amount: form.cod_amount, declared_value: form.declared_value, insured: form.insured, discount: form.discount, freight: form.freight,
}));
watch(priced, () => {
    clearTimeout(timer);
    timer = setTimeout(refreshQuote, 350);
}, { deep: true, immediate: true });

async function refreshQuote() {
    running?.abort();
    if (!form.service || form.pieces.some((p) => !p.weight)) { quote.value = null; quoteProblem.value = ''; return; }
    running = new AbortController();
    try {
        const response = await post(props.urls.quote, priced.value, running.signal);
        const body = await response.json();
        quote.value = response.ok ? body : null;
        quoteProblem.value = response.ok ? '' : body.message;
        if (response.ok) suggested.value = body.branch;
    } catch (e) {
        if (e.name !== 'AbortError') { quote.value = null; quoteProblem.value = 'The price could not be calculated. Check your connection.'; }
    }
}

async function submit() {
    if (sending.value) return;
    sending.value = true;
    problem.value = '';
    errors.value = {};
    try {
        // The same operation id on every try: if the first one did arrive, no second shipment is made.
        const response = await post(props.urls.store, { ...form, counter: props.counter, operation_id: props.operationId });
        const body = await response.json();
        if (response.ok) { window.location.assign(body.url); return; }
        errors.value = Object.fromEntries(Object.entries(body.errors ?? {}).map(([key, list]) => [key, list[0]]));
        problem.value = response.status === 419 ? 'Your session has ended. Open the page again to sign in.' : (body.errors ? 'Some fields need attention.' : body.message);
    } catch {
        problem.value = 'No answer from the server. Check your connection and press the button again; the shipment is not booked twice.';
    }
    sending.value = false;
    await nextTick();
    (document.querySelector('#booking .is-invalid') ?? summary.value)?.focus();
}
</script>

<template>
    <form novalidate @submit.prevent="submit">
        <div class="split">
            <div class="stack">
                <section v-if="origins.length > 1 || merchants.length" class="panel"><div class="panel-body pb-1"><div class="row g-3">
                    <div v-if="origins.length > 1" class="col-sm-6"><Field id="origin" v-model="form.origin_branch" label="Origin branch" :options="origins" :error="errors.origin_branch" /></div>
                    <div v-if="merchants.length" class="col-sm-6"><Field id="merchant" v-model="form.merchant" label="Merchant" optional blank="No merchant" :options="merchants" :error="errors.merchant" /></div>
                </div></div></section>
                <ContactPanel party="sender" title="Sender" :contact="form.sender" :errors="errors" :countries="countries" />
                <ContactPanel party="receiver" title="Receiver" :contact="form.receiver" :errors="errors" :countries="countries" />
                <section class="panel">
                    <div class="panel-head"><h2>Pieces</h2><button type="button" class="btn btn-sm btn-plain" @click="addPiece"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add a piece</button></div>
                    <div class="panel-body">
                        <div v-if="errors.pieces" class="invalid-feedback mb-2">{{ errors.pieces }}</div>
                        <fieldset v-for="(piece, i) in form.pieces" :key="i" class="piece">
                            <legend>Piece {{ i + 1 }}<span class="ms-auto">
                                <button type="button" class="btn btn-icon" :aria-label="`Copy piece ${i + 1}`" @click="copyPiece(i)"><i class="bi bi-copy" aria-hidden="true"></i></button>
                                <button v-if="form.pieces.length > 1" type="button" class="btn btn-icon" :aria-label="`Remove piece ${i + 1}`" @click="removePiece(i)"><i class="bi bi-trash" aria-hidden="true"></i></button></span></legend>
                            <div class="piece-grid">
                                <Field :id="`piece-${i}-weight`" v-model="piece.weight" label="Weight, kg" inputmode="decimal" :error="errors[`pieces.${i}.weight`]" />
                                <Field v-for="[key, name] in [['length', 'Length, cm'], ['width', 'Width, cm'], ['height', 'Height, cm']]" :id="`piece-${i}-${key}`" :key="key" v-model="piece[key]" :label="name" inputmode="decimal" :required="false" :error="errors[`pieces.${i}.${key}`]" />
                                <Field :id="`piece-${i}-contents`" v-model="piece.contents" class="contents" label="Contents" :required="false" :error="errors[`pieces.${i}.contents`]" />
                            </div>
                        </fieldset>
                    </div>
                </section>
            </div>
            <div class="stack side-stack">
                <section class="panel"><div class="panel-head"><h2>Service</h2></div><div class="panel-body">
                    <Field id="service" v-model="form.service" label="Service" :options="services" :error="errors.service" />
                    <Field id="category" v-model="form.category" label="Parcel category" optional blank="None" :options="categories" :error="errors.category" />
                    <Field id="destination" v-model="form.destination_branch" label="Destination branch" optional :blank="branchName ? `Automatic: ${branchName}` : 'Decide later'" :options="branches" :error="errors.destination_branch" />
                    <template v-if="!counter"><div class="row g-3">
                        <div class="col-sm-6"><Field id="pickup-date" v-model="form.pickup_date" type="date" label="Pickup date" optional :min="today" :error="errors.pickup_date" /></div>
                        <div class="col-sm-6"><Field id="pickup-window" v-model="form.pickup_window" label="Pickup time" optional blank="Any time" :options="windows.map((w) => ({ value: w, label: w }))" :error="errors.pickup_window" /></div>
                    </div></template>
                    <Field id="order-ref" v-model="form.order_ref" label="Order reference" optional :error="errors.order_ref" />
                    <Field id="instructions" v-model="form.instructions" label="Instructions" optional maxlength="500" :error="errors.instructions" />
                </div></section>
                <section class="panel"><div class="panel-head"><h2>Payment</h2></div><div class="panel-body">
                    <Field id="payment" v-model="form.payment_method" label="Charges are" :options="paymentOptions" :error="errors.payment_method" />
                    <Field id="cod" v-model="form.cod_amount" label="Cash on delivery" optional :prepend="currency" inputmode="decimal" hint="Collected from the receiver for the sender." :error="errors.cod_amount" />
                    <Field id="declared" v-model="form.declared_value" label="Declared value" optional :prepend="currency" inputmode="decimal" :error="errors.declared_value" />
                    <div class="form-check form-switch mb-3"><input id="insured" v-model="form.insured" class="form-check-input" type="checkbox" role="switch"><label class="form-check-label" for="insured">Insure for the declared value</label></div>
                    <div v-if="mayPrice" class="row g-3">
                        <div class="col-sm-6"><Field id="freight" v-model="form.freight" label="Freight" optional inputmode="decimal" hint="Replaces your rate." :error="errors.freight" /></div>
                        <div class="col-sm-6"><Field id="discount" v-model="form.discount" label="Discount" optional inputmode="decimal" :error="errors.discount" /></div>
                    </div>
                </div></section>
                <section class="panel price-box" aria-label="Price"><div class="panel-body" aria-live="polite">
                    <template v-if="quote">
                        <p class="soft mb-2 num">Charged for {{ Number(quote.chargeable) }} kg<template v-if="Number(quote.volumetric) > 0"> (weight {{ Number(quote.actual) }}, volume {{ Number(quote.volumetric) }})</template></p>
                        <table class="sums num"><tbody><tr v-for="c in quote.charges" :key="c.description"><th scope="row">{{ c.description }}</th><td>{{ c.amount }}</td></tr><tr class="total"><th scope="row">Total</th><td>{{ quote.total }}</td></tr></tbody></table>
                    </template>
                    <p v-else class="m-0" :class="{ soft: !quoteProblem }">{{ quoteProblem || 'Enter the weight to see the price.' }}</p>
                </div><div class="panel-foot">
                    <div v-if="problem" ref="summary" class="notice bad w-100" role="alert" tabindex="-1"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><p>{{ problem }}</p></div>
                    <button class="btn btn-primary" type="submit" :aria-disabled="sending"><span v-if="sending" class="spinner-border" aria-hidden="true"></span>{{ counter ? 'Accept parcel' : 'Book shipment' }}</button>
                </div></section>
            </div>
        </div>
    </form>
</template>
