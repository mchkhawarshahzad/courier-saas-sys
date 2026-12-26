<script setup>
import { nextTick, reactive, ref, watch } from 'vue';
import Field from '../booking/Field.vue';
import { firstErrors, send, t } from '../t';

const props = defineProps({ url: String, currency: String, country: String, services: Array, countries: Array, zones: Array, kinds: Array, bases: Array, initial: Object });
const form = reactive(props.initial);
const errors = ref({});
const message = ref('');
const failed = ref(false);
const sending = ref(false);
const dirty = ref(false);
watch(form, () => { dirty.value = true; message.value = ''; }, { deep: true });
window.addEventListener('beforeunload', (e) => { if (dirty.value) e.preventDefault(); });

const places = [{ value: 'any', label: 'Anywhere' }, { value: 'country', label: 'A country' }, { value: 'zone', label: 'An area' }, { value: 'city', label: 'A city' }];
const scopes = [{ value: 'domestic', label: 'Domestic only' }, { value: 'international', label: 'International only' }];
const usual = { fuel: ['Fuel surcharge', 'freight'], remote: ['Remote area', 'fixed'], other: ['Handling', 'fixed'], cod: ['Cash on delivery fee', 'cod'], insurance: ['Insurance', 'value'], return: ['Return charge', 'freight'] };
const slab = () => ({ weight_to: null, amount: null, step: null, per_step: null });
const focus = async (id) => { await nextTick(); document.getElementById(id)?.focus(); };
const addRule = () => { form.rules.push({ service: props.services[0]?.value ?? null, scope: null, from_kind: 'any', from_country: props.country, to_kind: 'any', to_country: props.country, slabs: [slab()] }); focus(`r${form.rules.length - 1}-service`); };
const copyRule = (i) => { form.rules.splice(i + 1, 0, JSON.parse(JSON.stringify(form.rules[i]))); focus(`r${i + 1}-service`); };
const addSlab = (i) => { form.rules[i].slabs.push(slab()); focus(`r${i}-s${form.rules[i].slabs.length - 1}-weight_to`); };
const addSurcharge = () => { form.surcharges.push({ kind: 'fuel', name: usual.fuel[0], basis: usual.fuel[1], value: null, minimum: null, maximum: null, zone: null, service: null, is_taxable: true }); focus(`x${form.surcharges.length - 1}-kind`); };
const chooseKind = (s, kind) => { if (Object.values(usual).some(([name]) => name === s.name)) [s.name, s.basis] = usual[kind]; s.kind = kind; };
const unit = (basis) => (['freight', 'cod', 'value'].includes(basis) ? '%' : props.currency);

async function save() {
    if (sending.value) return;
    sending.value = true;
    errors.value = {};
    failed.value = false;
    try {
        const response = await send(props.url, form, { method: 'PUT' });
        const body = await response.json();
        failed.value = !response.ok;
        errors.value = firstErrors(body);
        message.value = body.errors ? 'Some fields need attention.' : response.status === 419 ? 'Your session has ended. Open the page again to sign in.' : body.message;
        if (response.ok) dirty.value = false;
    } catch {
        failed.value = true;
        message.value = 'No answer from the server. Your changes are still here; try again.';
    }
    sending.value = false;
    await nextTick();
    if (failed.value) (document.querySelector('#prices .is-invalid') ?? document.getElementById('prices-message'))?.focus();
}
</script>

<template>
    <form novalidate class="stack" @submit.prevent="save">
        <section v-for="(r, i) in form.rules" :key="i" class="panel">
            <div class="panel-head"><h2>Price {{ i + 1 }}</h2><span>
                <button type="button" class="btn btn-icon" :aria-label="`Copy price ${i + 1}`" @click="copyRule(i)"><i class="bi bi-copy" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-icon" :aria-label="`Remove price ${i + 1}`" @click="form.rules.splice(i, 1)"><i class="bi bi-trash" aria-hidden="true"></i></button></span></div>
            <div class="panel-body">
                <div class="row g-3">
                    <div class="col-sm-6 col-lg-3"><Field :id="`r${i}-service`" v-model="r.service" label="Service" :options="services" :error="errors[`rules.${i}.service`]" /></div>
                    <div class="col-sm-6 col-lg-3"><Field :id="`r${i}-scope`" v-model="r.scope" label="Shipments" blank="Domestic and international" optional hide-optional :options="scopes" /></div>
                    <div v-for="side in ['from', 'to']" :key="side" class="col-sm-6 col-lg-3">
                        <Field :id="`r${i}-${side}`" v-model="r[`${side}_kind`]" :label="side === 'from' ? 'From' : 'To'" :options="places" />
                        <Field v-if="['country', 'city'].includes(r[`${side}_kind`])" :id="`r${i}-${side}-country`" v-model="r[`${side}_country`]" :label="side === 'from' ? 'From country' : 'To country'" :options="countries" :error="errors[`rules.${i}.${side}_country`]" />
                        <Field v-if="r[`${side}_kind`] === 'city'" :id="`r${i}-${side}-city`" v-model="r[`${side}_city`]" :label="side === 'from' ? 'From city' : 'To city'" :error="errors[`rules.${i}.${side}_city`]" />
                        <Field v-if="r[`${side}_kind`] === 'zone'" :id="`r${i}-${side}-zone`" v-model="r[`${side}_zone`]" :label="side === 'from' ? 'From area' : 'To area'" blank="Choose" :options="zones" :hint="zones.length ? '' : 'Add areas on the Areas page first.'" />
                    </div>
                </div>
                <div v-for="(s, j) in r.slabs" :key="j" class="row g-2 align-items-end" role="group" :aria-label="`Weight ${j + 1} of price ${i + 1}`">
                    <div v-for="[key, name] in [['weight_to', 'Up to kg'], ['amount', `Price, ${currency}`], ['per_step', 'Then per step'], ['step', 'Step, kg']]" :key="key" class="col-6 col-md">
                        <Field :id="`r${i}-s${j}-${key}`" v-model="s[key]" :label="name" inputmode="decimal" optional hide-optional :placeholder="key === 'weight_to' ? 'Above' : (key === 'step' ? '1 kg, exact' : '')" :disabled="['step', 'per_step'].includes(key) && !!s.weight_to" :error="errors[`rules.${i}.slabs.${j}.${key}`]" /></div>
                    <div class="col-auto pb-3"><button type="button" class="btn btn-icon" :aria-label="`Remove weight ${j + 1} of price ${i + 1}`" @click="r.slabs.splice(j, 1)"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>
                </div>
                <button type="button" class="btn btn-sm btn-plain mb-3" @click="addSlab(i)"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add a weight</button>
                <details :open="!!(r.per_km || r.extra_piece || r.minimum)"><summary>Distance, further pieces and minimum</summary><div class="row g-3 mt-1">
                    <div v-for="[key, name] in [['per_km', 'Per km'], ['free_km', 'Km included'], ['extra_piece', 'Each further piece'], ['minimum', 'At least']]" :key="key" class="col-6 col-md-3"><Field :id="`r${i}-${key}`" v-model="r[key]" :label="name" inputmode="decimal" optional hide-optional :error="errors[`rules.${i}.${key}`]" /></div></div></details>
            </div>
        </section>
        <div class="d-flex flex-wrap gap-3 align-items-center"><button type="button" class="btn btn-plain" @click="addRule"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add a price</button><span class="soft">The most exact place wins: city, then area, country, anywhere. Leave “Up to kg” empty in the last row for everything heavier.</span></div>
        <section class="panel"><div class="panel-head"><h2>Surcharges and fees</h2><button type="button" class="btn btn-sm btn-plain" @click="addSurcharge"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add a surcharge</button></div><div class="panel-body">
            <p v-if="!form.surcharges.length" class="soft m-0">None. Fuel, remote areas, cash on delivery, insurance and returns can be charged here.</p>
            <fieldset v-for="(s, i) in form.surcharges" :key="i" class="piece"><legend>{{ s.name || `Surcharge ${i + 1}` }}<button type="button" class="btn btn-icon ms-auto" :aria-label="`Remove ${s.name || `surcharge ${i + 1}`}`" @click="form.surcharges.splice(i, 1)"><i class="bi bi-trash" aria-hidden="true"></i></button></legend>
                <div class="row g-3">
                    <div class="col-sm-6 col-lg-3"><Field :id="`x${i}-kind`" :model-value="s.kind" label="Kind" :options="kinds" @update:model-value="(v) => chooseKind(s, v)" /></div>
                    <div class="col-sm-6 col-lg-3"><Field :id="`x${i}-name`" v-model="s.name" label="Name for the customer" maxlength="60" :error="errors[`surcharges.${i}.name`]" /></div>
                    <div class="col-sm-6 col-lg-3"><Field :id="`x${i}-basis`" v-model="s.basis" label="Counted as" :options="bases" /></div>
                    <div class="col-sm-6 col-lg-3"><Field :id="`x${i}-value`" v-model="s.value" label="Value" inputmode="decimal" :prepend="unit(s.basis)" :error="errors[`surcharges.${i}.value`]" /></div>
                    <div class="col-6 col-lg-3"><Field :id="`x${i}-minimum`" v-model="s.minimum" label="At least" inputmode="decimal" optional hide-optional :error="errors[`surcharges.${i}.minimum`]" /></div>
                    <div class="col-6 col-lg-3"><Field :id="`x${i}-maximum`" v-model="s.maximum" label="At most" inputmode="decimal" optional hide-optional :error="errors[`surcharges.${i}.maximum`]" /></div>
                    <div class="col-sm-6 col-lg-3"><Field :id="`x${i}-zone`" v-model="s.zone" label="Only in the area" blank="Everywhere" optional hide-optional :options="zones" /></div>
                    <div class="col-sm-6 col-lg-3"><Field :id="`x${i}-service`" v-model="s.service" label="Only for" blank="Every service" optional hide-optional :options="services" /></div>
                </div>
                <div class="form-check form-switch mb-3"><input :id="`x${i}-tax`" v-model="s.is_taxable" class="form-check-input" type="checkbox" role="switch"><label class="form-check-label" :for="`x${i}-tax`">Taxed</label></div>
            </fieldset></div></section>
        <section class="panel"><div class="panel-body"><div class="row g-3"><div class="col-sm-4"><Field id="weight-step" v-model="form.weight_step" label="Round weights up to steps of" prepend="kg" inputmode="decimal" :error="errors.weight_step" /></div><div class="col-sm-8"><Field id="note" v-model="form.note" label="Note on this version" optional maxlength="255" /></div></div></div>
            <div class="panel-foot"><div v-if="message" id="prices-message" class="notice w-100" :class="{ bad: failed }" :role="failed ? 'alert' : 'status'" tabindex="-1"><i class="bi" :class="failed ? 'bi-exclamation-octagon' : 'bi-check-circle'" aria-hidden="true"></i><p>{{ message }}</p></div>
                <button class="btn btn-primary" type="submit" :aria-disabled="sending"><span v-if="sending" class="spinner-border" aria-hidden="true"></span>Save draft</button><span v-if="dirty" class="soft">Not saved yet</span></div></section>
    </form>
</template>
