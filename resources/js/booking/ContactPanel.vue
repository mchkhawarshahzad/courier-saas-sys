<script setup>
import Field from './Field.vue';

defineProps({ party: { type: String, required: true }, title: { type: String, required: true }, contact: { type: Object, required: true }, errors: { type: Object, required: true }, countries: { type: Array, required: true } });
</script>

<template>
    <section class="panel">
        <div class="panel-head"><h2>{{ title }}</h2><slot /></div>
        <div class="panel-body">
            <slot name="top" />
            <div class="row g-3">
                <div class="col-sm-6"><Field :id="`${party}-name`" v-model="contact.name" :label="t('Name')" :error="errors[`${party}.name`]" /></div>
                <div class="col-sm-6"><Field :id="`${party}-company`" v-model="contact.company" :label="t('Company')" optional :error="errors[`${party}.company`]" /></div>
            </div>
            <div class="row g-3">
                <div class="col-sm-6"><Field :id="`${party}-phone`" v-model="contact.phone" type="tel" :label="t('Phone')" :error="errors[`${party}.phone`]" /></div>
                <div class="col-sm-6"><Field :id="`${party}-email`" v-model="contact.email" type="email" :label="t('Email')" optional :error="errors[`${party}.email`]" /></div>
            </div>
            <Field :id="`${party}-line1`" v-model="contact.line1" :label="t('Address')" :error="errors[`${party}.line1`]" />
            <Field :id="`${party}-line2`" v-model="contact.line2" :label="t('Address line 2')" optional :error="errors[`${party}.line2`]" />
            <div class="row g-3">
                <div class="col-sm-6"><Field :id="`${party}-city`" v-model="contact.city" :label="t('City')" :error="errors[`${party}.city`]" /></div>
                <div class="col-sm-6"><Field :id="`${party}-state`" v-model="contact.state" :label="t('State or region')" optional :error="errors[`${party}.state`]" /></div>
            </div>
            <div class="row g-3">
                <div class="col-sm-6"><Field :id="`${party}-postcode`" v-model="contact.postal_code" :label="t('Postcode')" optional :error="errors[`${party}.postal_code`]" /></div>
                <div class="col-sm-6"><Field :id="`${party}-country`" v-model="contact.country" :label="t('Country')" :options="countries" :error="errors[`${party}.country`]" /></div>
            </div>
        </div>
    </section>
</template>
