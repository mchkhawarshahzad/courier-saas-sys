import { createApp } from 'vue';
import BookingForm from './booking/BookingForm.vue';

const root = document.getElementById('booking');
if (root) createApp(BookingForm, JSON.parse(root.dataset.props)).mount(root);
