import 'bootstrap/js/dist/dropdown';
import { startTheme } from './modules/theme';
import { startForms } from './modules/forms';
import { startPush } from './modules/push';

startTheme();
startForms();
startPush();

const toggle = document.querySelector('[data-nav-toggle]');
toggle?.addEventListener('click', () => {
    const open = document.getElementById(toggle.getAttribute('aria-controls')).classList.toggle('open');
    toggle.setAttribute('aria-expanded', String(open));
});

// Track, price and booking share one panel. Without scripts all three show.
document.querySelectorAll('[role="tablist"]').forEach((list) => {
    const tabs = [...list.querySelectorAll('[role="tab"]')];
    const choose = (tab, focus) => {
        tabs.forEach((t) => {
            const on = t === tab;
            t.setAttribute('aria-selected', String(on));
            t.tabIndex = on ? 0 : -1;
            document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
        });
        if (focus) tab.focus();
    };
    list.hidden = false;
    choose(tabs[0]);
    list.addEventListener('click', (e) => { const tab = e.target.closest('[role="tab"]'); if (tab) choose(tab); });
    list.addEventListener('keydown', (e) => {
        const forward = document.documentElement.dir === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
        const step = { [forward]: 1, [forward === 'ArrowRight' ? 'ArrowLeft' : 'ArrowRight']: -1 }[e.key];
        if (step) choose(tabs[(tabs.indexOf(document.activeElement) + step + tabs.length) % tabs.length], true);
    });
});

const map = document.getElementById('branch-map');
if (map) import('./branch-map').then(({ drawMap }) => drawMap(map));
