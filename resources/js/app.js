import 'bootstrap/js/dist/dropdown';
import Modal from 'bootstrap/js/dist/modal';
import { startTheme } from './modules/theme';
import { startSidebar } from './modules/sidebar';
import { startPalette } from './modules/palette';
import { startForms } from './modules/forms';
import { startPush } from './modules/push';
import { startCharts } from './modules/charts';
import { startSignup } from './modules/signup';
import { startScan } from './modules/scan';
import { startHandOver } from './modules/hand-over';
import { startMaps } from './modules/maps';
import { startLive } from './modules/live';
import { startRates } from './modules/rates';

startTheme();
startSidebar();
startPalette();
startScan(); // before the forms, so a scan is not taken for a submit that leaves the page
startForms();
startPush();
startCharts();
startSignup();
startHandOver();
startMaps();
startRates();
startLive();

// A form inside a dialog came back with errors: show it again.
document.querySelectorAll('.modal[data-reopen]').forEach((el) => Modal.getOrCreateInstance(el).show());
