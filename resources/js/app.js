import 'bootstrap/js/dist/dropdown';
import Modal from 'bootstrap/js/dist/modal';
import { startTheme } from './modules/theme';
import { startSidebar } from './modules/sidebar';
import { startPalette } from './modules/palette';
import { startForms } from './modules/forms';
import { startCharts } from './modules/charts';
import { startSignup } from './modules/signup';

startTheme();
startSidebar();
startPalette();
startForms();
startCharts();
startSignup();

// A form inside a dialog came back with errors: show it again.
document.querySelectorAll('.modal[data-reopen]').forEach((el) => Modal.getOrCreateInstance(el).show());
