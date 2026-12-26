<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import ContactPanel from './ContactPanel.vue';
import AddressPicker from './AddressPicker.vue';
import { firstErrors, send, t } from '../t';
import Field from './Field.vue';

const props = defineProps({
    mode: { type: String, default: 'staff' }, mayCollect: Boolean, mayRemember: Boolean, trap: Boolean, places: { type: Array, default: () => [] }, terms: { type: String, default: '' },
    operationId: String, urls: Object, currency: String, currencies: { type: Array, default: () => [] }, mayPrice: Boolean, countries: Array, services: Array, categories: Array,
    origins: Array, branches: Array, merchants: Array, payments: Object, windows: Array, today: String, initial: Object,
});

const form = reactive({
    merchant: null, order_ref: null, category: null, cod_amount: null, declared_value: null, insured: false, discount: null, freight: null, promo_code: null, currency: null,
    instructions: null, pickup_date: null, pickup_window: null, address: null, ...props.initial,
});
const counter = props.mode === 'counter';
const online = props.mode === 'online';
const remember = ref(false);
const website = ref('');
const place = computed(() => props.places.find((p) => p.value === form.address));
const lineOf = (c) => [c.name, c.line1, c.city, c.phone].filter(Boolean).join(', ');
watch(place, (now, before) => { if (now) form.sender = { ...now.contact }; else if (before) form.sender = Object.fromEntries(Object.keys(form.sender).map((k) => [k, k === 'country' ? form.sender.country : null])); });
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
    .filter(([key]) => online || key !== 'account' || merchant.value?.account).map(([value, label]) => ({ value, label })));
const money = computed(() => form.currency ?? merchant.value?.currency ?? props.currency);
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

// The price follows the form. Only the newest answer counts.
let timer;
let running;
const priced = computed(() => ({
    service: form.service, merchant: form.merchant, origin_branch: form.origin_branch, destination_branch: form.destination_branch, currency: form.currency, promo_code: form.promo_code,
    sender: { country: form.sender.country, city: form.sender.city, postal_code: form.sender.postal_code }, receiver: { country: form.receiver.country, city: form.receiver.city, postal_code: form.receiver.postal_code },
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
        const response = await send(props.urls.quote, priced.value, { signal: running.signal });
        const body = await response.json();
        quote.value = response.ok ? body : null;
        quoteProblem.value = response.ok ? '' : body.message;
        if (response.ok) suggested.value = body.branch;
    } catch (e) {
        if (e.name !== 'AbortError') { quote.value = null; quoteProblem.value = t('The price could not be calculated. Check your connection.'); }
    }
}

async function submit() {
    if (sending.value) return;
    sending.value = true;
    problem.value = '';
    errors.value = {};
    try {
        // The same operation id on every try: if the first one did arrive, no second shipment is made.
        const response = await send(props.urls.store, { ...form, counter, remember: remember.value, website: website.value, operation_id: props.operationId });
        const body = await response.json();
        if (response.ok) { window.location.assign(body.url); return; }
        errors.value = firstErrors(body);
        problem.value = response.status === 419 ? t('Your session has ended. Open the page again to sign in.') : (body.errors ? t('Some fields need attention.') : body.message);
    } catch {
        problem.value = t('No answer from the server. Check your connection and press the button again; the shipment is not booked twice.');
    }
    sending.value = false;
    await nextTick();
    (document.querySelector('#booking .is-invalid') ?? summary.value)?.focus();
}
</script>

<template>
    <form novalidate @submit.prevent="submit">
        <div v-if="mode === 'online' && trap" class="w-trap" aria-hidden="true"><label for="website">Website</label><input id="website" v-model="website" tabindex="-1" autocomplete="off"></div>
        <div class="split">
            <div class="stack">
                <section v-if="origins.length > 1 || merchants.length" class="panel"><div class="panel-body pb-1"><div class="row g-3">
                    <div v-if="origins.length > 1" class="col-sm-6"><Field id="origin" v-model="form.origin_branch" :label="t('Origin branch')" :options="origins" :error="errors.origin_branch" /></div>
                    <div v-if="merchants.length" class="col-sm-6"><Field id="merchant" v-model="form.merchant" :label="t('Merchant')" optional :blank="t('No merchant')" :options="merchants" :error="errors.merchant" /></div>
                </div></div></section>
                <section v-if="places.length" class="panel"><div class="panel-head"><h2>{{ t('Sender') }}</h2></div><div class="panel-body pb-1">
                    <Field id="place" v-model="form.address" :label="t('Collect from')" :blank="t('Another address')" :options="places" optional hide-optional :hint="place ? lineOf(place.contact) : ''" :error="errors.address" />
                </div></section>
                <ContactPanel v-if="!place" party="sender" :title="places.length ? t('Other sender address') : t('Sender')" :contact="form.sender" :errors="errors" :countries="countries" />
                <ContactPanel party="receiver" :title="t('Receiver')" :contact="form.receiver" :errors="errors" :countries="countries">
                    <template v-if="urls.recipients" #top><AddressPicker :url="urls.recipients" @choose="(c) => Object.assign(form.receiver, c)" /></template>
                    <template v-if="mayRemember" #bottom><div class="form-check"><input id="remember" v-model="remember" class="form-check-input" type="checkbox"><label class="form-check-label" for="remember">{{ t('Keep this receiver in my address book') }}</label></div></template>
                </ContactPanel>
                <section class="panel">
                    <div class="panel-head"><h2>{{ t('Pieces') }}</h2><button type="button" class="btn btn-sm btn-plain" @click="addPiece"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ t('Add a piece') }}</button></div>
                    <div class="panel-body">
                        <div v-if="errors.pieces" class="invalid-feedback mb-2">{{ errors.pieces }}</div>
                        <fieldset v-for="(piece, i) in form.pieces" :key="i" class="piece">
                            <legend>{{ t('Piece :n', { n: i + 1 }) }}<span class="ms-auto">
                                <button type="button" class="btn btn-icon" :aria-label="t('Copy piece :n', { n: i + 1 })" @click="copyPiece(i)"><i class="bi bi-copy" aria-hidden="true"></i></button>
                                <button v-if="form.pieces.length > 1" type="button" class="btn btn-icon" :aria-label="t('Remove piece :n', { n: i + 1 })" @click="removePiece(i)"><i class="bi bi-trash" aria-hidden="true"></i></button></span></legend>
                            <div class="piece-grid">
                                <Field :id="`piece-${i}-weight`" v-model="piece.weight" :label="t('Weight, kg')" inputmode="decimal" :error="errors[`pieces.${i}.weight`]" />
                                <Field v-for="[key, name] in [['length', t('Length, cm')], ['width', t('Width, cm')], ['height', t('Height, cm')]]" :id="`piece-${i}-${key}`" :key="key" v-model="piece[key]" :label="name" inputmode="decimal" :required="false" :error="errors[`pieces.${i}.${key}`]" />
                                <Field :id="`piece-${i}-contents`" v-model="piece.contents" class="contents" :label="t('Contents')" :required="false" :error="errors[`pieces.${i}.contents`]" />
                            </div>
                        </fieldset>
                        <p v-if="form.sender.country !== form.receiver.country" class="soft small mb-0">{{ t('After booking, declare the goods for customs. The parcel cannot leave without it.') }}</p>
                    </div>
                </section>
            </div>
            <div class="stack side-stack">
                <section class="panel"><div class="panel-head"><h2>{{ t('Service') }}</h2></div><div class="panel-body">
                    <Field id="service" v-model="form.service" :label="t('Service')" :options="services" :error="errors.service" />
                    <Field v-if="categories.length" id="category" v-model="form.category" :label="t('Parcel category')" optional :blank="t('None')" :options="categories" :error="errors.category" />
                    <Field v-if="!online" id="destination" v-model="form.destination_branch" :label="t('Destination branch')" optional :blank="branchName ? t('Automatic: :branch', { branch: branchName }) : t('Decide later')" :options="branches" :error="errors.destination_branch" />
                    <template v-if="!counter"><div class="row g-3">
                        <div class="col-sm-6"><Field id="pickup-date" v-model="form.pickup_date" type="date" :label="t('Pickup date')" optional :min="today" :error="errors.pickup_date" /></div>
                        <div class="col-sm-6"><Field id="pickup-window" v-model="form.pickup_window" :label="t('Pickup time')" optional :blank="t('Any time')" :options="windows.map((w) => ({ value: w, label: w }))" :error="errors.pickup_window" /></div>
                    </div></template>
                    <Field id="order-ref" v-model="form.order_ref" :label="t('Order reference')" optional :error="errors.order_ref" />
                    <Field id="instructions" v-model="form.instructions" :label="t('Instructions')" optional maxlength="500" :error="errors.instructions" />
                </div></section>
                <section class="panel"><div class="panel-head"><h2>{{ t('Payment') }}</h2></div><div class="panel-body">
                    <Field id="payment" v-model="form.payment_method" :label="t('Charges are')" :options="paymentOptions" :error="errors.payment_method" />
                    <Field v-if="mode !== 'online' && currencies.length > 1" id="currency" v-model="form.currency" :label="t('Currency')" optional hide-optional :blank="merchant?.currency ?? currency" :options="currencies.map((c) => ({ value: c, label: c }))" :error="errors.currency" />
                    <Field v-if="mayCollect" id="cod" v-model="form.cod_amount" :label="t('Cash on delivery')" optional :prepend="money" inputmode="decimal" :hint="t('Collected from the receiver for the sender.')" :error="errors.cod_amount" />
                    <Field id="declared" v-model="form.declared_value" :label="t('Declared value')" optional :prepend="money" inputmode="decimal" :error="errors.declared_value" />
                    <div class="form-check form-switch mb-3"><input id="insured" v-model="form.insured" class="form-check-input" type="checkbox" role="switch"><label class="form-check-label" for="insured">{{ t('Insure for the declared value') }}</label></div>
                    <Field id="promo" v-model="form.promo_code" :label="t('Promotion code')" optional maxlength="30" :error="errors.promo_code" />
                    <div v-if="mayPrice" class="row g-3">
                        <div class="col-sm-6"><Field id="freight" v-model="form.freight" :label="t('Freight')" optional inputmode="decimal" :hint="t('Replaces your price.')" :error="errors.freight" /></div>
                        <div class="col-sm-6"><Field id="discount" v-model="form.discount" :label="t('Discount')" optional inputmode="decimal" :error="errors.discount" /></div>
                    </div>
                </div></section>
                <section class="panel price-box" :aria-label="t('Price')"><div class="panel-body" aria-live="polite">
                    <template v-if="quote">
                        <p class="soft mb-2 num">{{ t('Charged for :n kg', { n: Number(quote.chargeable) }) }}<template v-if="Number(quote.volumetric) > 0"> ({{ t('weight :a, volume :b', { a: Number(quote.actual), b: Number(quote.volumetric) }) }})</template></p>
                        <table class="sums num"><tbody><tr v-for="c in quote.charges" :key="c.description"><th scope="row">{{ c.description }}</th><td>{{ c.amount }}</td></tr><tr class="total"><th scope="row">{{ t('Total') }}</th><td>{{ quote.total }}</td></tr></tbody></table>
                    </template>
                    <p v-else class="m-0" :class="{ soft: !quoteProblem }">{{ quoteProblem || t('Enter the weight to see the price.') }}</p>
                </div><div class="panel-foot">
                    <div v-if="problem" ref="summary" class="notice bad w-100" role="alert" tabindex="-1"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><p>{{ problem }}</p></div>
                    <button class="btn btn-primary" type="submit" :aria-disabled="sending"><span v-if="sending" class="spinner-border" aria-hidden="true"></span>{{ counter ? t('Accept parcel') : t('Book shipment') }}</button>
                    <p v-if="terms" class="soft small m-0">{{ t('By booking you accept our terms.') }} <a :href="terms" target="_blank">{{ t('Read the terms') }}</a></p>
                </div></section>
            </div>
        </div>
    </form>
</template>
