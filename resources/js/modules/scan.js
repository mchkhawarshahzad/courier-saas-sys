import { t, send } from '../t';
import { refreshParts } from './parts';

// Scanners type a code and press Enter. Codes are sent one after another, so a fast scanner never loses one.
export function startScan() {
    document.querySelectorAll('form[data-scan]').forEach((form) => {
        const input = form.elements.code;
        const result = form.querySelector('[data-scan-result]');
        const log = form.dataset.log && document.getElementById(form.dataset.log);
        let queue = Promise.resolve();
        let waiting = 0;

        const say = (text, tone) => { result.textContent = text; result.className = `scan-result ${tone}`; };
        const note = (code, text, tone) => {
            if (!log) return;
            log.querySelector('[data-empty]')?.remove();
            const row = document.createElement('li');
            const left = document.createElement('span');
            const right = document.createElement('span');
            left.className = 'mono';
            left.textContent = code;
            right.className = tone === 'good' ? 'soft' : 'text-bad';
            right.textContent = text;
            row.append(left, right);
            log.prepend(row);
        };

        form.addEventListener('submit', (e) => {
            e.preventDefault();
            e.stopImmediatePropagation();
            const code = input.value.trim();
            if (!code) return;
            const data = new FormData(form);
            const extras = form.querySelector('details');
            form.reset();
            if (extras) extras.open = false;
            input.focus();
            waiting += 1;
            queue = queue.then(async () => {
                try {
                    const response = await send(form.action, data);
                    const body = await response.json().catch(() => ({}));
                    const text = body.message ?? t('This did not work. Try again.');
                    const tone = response.ok ? body.tone ?? 'good' : 'bad';
                    say(`${body.code ?? code.toUpperCase()}: ${text}`, tone);
                    note(body.code ?? code.toUpperCase(), text, tone);
                    navigator.vibrate?.(response.ok ? 40 : [80, 60, 80]);
                    if (response.ok && body.left === 0) {
                        if (form.dataset.back) location.assign(form.dataset.back);
                        else if (form.closest('.rider-main')) location.reload();
                    }
                } catch {
                    say(`${code}: ${t('No connection. Scan it again.')}`, 'bad');
                    note(code, t('No connection. Scan it again.'), 'bad');
                }
                waiting -= 1;
                if (!waiting) await refreshParts();
            });
        });

        // The keyboard of a phone opens only when asked for.
        if (matchMedia('(pointer: fine)').matches) input.focus();
    });
}
