export function startForms() {
    confirmBeforeSubmit();
    showProgress();
    toasts();
    priceRows();
    unlimitedToggles();
    planPriceFill();
    permissionGroups();

    document.querySelectorAll('select[data-autosubmit]').forEach((s) => s.addEventListener('change', () => s.form.requestSubmit()));
}

// <form data-confirm="Question" data-confirm-text="Consequence" data-confirm-button="Verb">
function confirmBeforeSubmit() {
    const dialog = document.getElementById('confirm');
    if (!dialog) return;

    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!form.dataset.confirm || form.dataset.confirmed) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        const submitter = e.submitter;
        dialog.querySelector('h2').textContent = form.dataset.confirm;
        dialog.querySelector('p').textContent = form.dataset.confirmText ?? '';
        const ok = dialog.querySelector('[value="ok"]');
        ok.textContent = form.dataset.confirmButton ?? 'Continue';
        dialog.returnValue = '';
        dialog.showModal();
        dialog.addEventListener('close', () => {
            if (dialog.returnValue !== 'ok') return;
            form.dataset.confirmed = '1';
            form.requestSubmit(submitter);
        }, { once: true });
    }, true);
}

// Blocks a second submit and shows that work is under way.
function showProgress() {
    document.addEventListener('submit', (e) => {
        if (e.defaultPrevented) return;
        const button = e.submitter ?? e.target.querySelector('[type="submit"]');
        if (!button || e.target.method === 'get') return;
        // After this tick, so the button's own name and value are still sent.
        setTimeout(() => {
            button.disabled = true;
            const spinner = document.createElement('span');
            spinner.className = 'spinner-border';
            spinner.setAttribute('aria-hidden', 'true');
            button.prepend(spinner);
        });
    });
    // Restored from the back/forward cache: usable again.
    window.addEventListener('pageshow', (e) => { if (e.persisted) location.reload(); });
}

function toasts() {
    document.querySelectorAll('.toast-note').forEach((note) => {
        note.querySelector('button').addEventListener('click', () => note.remove());
        if (!note.classList.contains('bad')) setTimeout(() => note.remove(), 6000);
    });
}

function priceRows() {
    const box = document.querySelector('[data-price-rows]');
    if (!box) return;
    const template = document.getElementById('price-row');
    let next = box.children.length;
    document.querySelector('[data-price-add]').addEventListener('click', () => {
        box.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__i__', next++));
        box.lastElementChild.querySelector('select').focus();
    });
    box.addEventListener('click', (e) => {
        const remove = e.target.closest('[data-price-remove]');
        if (remove) remove.closest('[data-price-row]').remove();
    });
}

function unlimitedToggles() {
    document.querySelectorAll('[data-unlimited]').forEach((box) => {
        const field = document.getElementById(box.dataset.unlimited);
        const sync = () => { field.disabled = box.checked; };
        sync();
        box.addEventListener('change', sync);
    });
}

// Choosing a plan and interval fills in its list price; the amount stays editable.
function planPriceFill() {
    document.querySelectorAll('[data-plan-terms]').forEach((box) => {
        const prices = JSON.parse(box.dataset.planTerms);
        const [plan, interval, currency, amount] = ['plan', 'interval', 'currency', 'amount'].map((n) => box.querySelector(`[name="${n}"]`));
        const fill = () => {
            const price = prices[plan.value]?.[`${currency.value}.${interval.value}`];
            if (price !== undefined) amount.value = price;
        };
        [plan, interval, currency].forEach((el) => el.addEventListener('change', fill));
    });
}

function permissionGroups() {
    document.querySelectorAll('[data-check-all]').forEach((all) => {
        const boxes = [...document.querySelectorAll(`[data-group="${all.dataset.checkAll}"]:not(:disabled)`)];
        const sync = () => {
            const on = boxes.filter((b) => b.checked).length;
            all.checked = boxes.length > 0 && on === boxes.length;
            all.indeterminate = on > 0 && on < boxes.length;
        };
        sync();
        all.addEventListener('change', () => boxes.forEach((b) => { b.checked = all.checked; }));
        boxes.forEach((b) => b.addEventListener('change', sync));
    });
}
