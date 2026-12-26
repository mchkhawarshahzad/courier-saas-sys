export function startForms() {
    confirmBeforeSubmit();
    showProgress();
    toasts();
    priceRows();
    unlimitedToggles();
    planPriceFill();
    permissionGroups();
    rows();
    needsSelection();
    stepFields();
    dependentFields();
    refreshWhileWorking();
    copyButtons();

    document.querySelectorAll('select[data-autosubmit]').forEach((s) => s.addEventListener('change', () => s.form.requestSubmit()));
}

// <button data-copy="#input" data-copied="Copied">
function copyButtons() {
    document.querySelectorAll('[data-copy]').forEach((button) => button.addEventListener('click', async () => {
        const input = document.querySelector(button.dataset.copy);
        input.select();
        try { await navigator.clipboard.writeText(input.value); } catch { document.execCommand('copy'); }
        button.textContent = button.dataset.copied;
    }));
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

// <div data-rows="x">, a <template id="x-row"> and a button data-row-add="x".
function rows() {
    document.querySelectorAll('[data-rows]').forEach((box) => {
        const name = box.dataset.rows;
        let next = box.children.length;
        document.querySelector(`[data-row-add="${name}"]`)?.addEventListener('click', () => {
            document.querySelector(`[data-rows-empty="${name}"]`)?.remove();
            box.insertAdjacentHTML('beforeend', document.getElementById(`${name}-row`).innerHTML.replaceAll('__i__', next++));
            box.lastElementChild.querySelector('input').focus();
        });
        box.addEventListener('click', (e) => e.target.closest('[data-row-remove]')?.closest('[data-row]').remove());
    });
}

// A button for selected rows does nothing until one is selected.
function needsSelection() {
    document.querySelectorAll('[data-needs]').forEach((button) => {
        const sync = () => { button.disabled = !document.querySelector(`[data-group="${button.dataset.needs}"]:checked`); };
        sync();
        document.addEventListener('change', sync);
        window.addEventListener('pageshow', sync);
    });
}

// Each shipment status asks only for what it needs.
function stepFields() {
    document.querySelectorAll('[data-steps]').forEach((form) => {
        const steps = JSON.parse(form.dataset.steps);
        const remarks = form.querySelector('[name="remarks"]');
        const optional = remarks.closest('.mb-3').querySelector('.optional');
        const sync = () => {
            const step = steps[form.elements.to.value] ?? {};
            form.querySelector('[data-step="branch"]').hidden = !step.branch;
            optional.hidden = step.remarks;
            remarks.required = step.remarks;
        };
        form.elements.to.addEventListener('change', sync);
        sync();
    });
}

// <select data-shows="x" data-shows-for="a b"> shows the element data-shown="x" while one of these values is chosen.
function dependentFields() {
    document.querySelectorAll('select[data-shows]').forEach((select) => {
        const target = select.form.querySelector(`[data-shown="${select.dataset.shows}"]`);
        const values = (select.dataset.showsFor ?? '').split(' ');
        // Or one block for each value: data-shown="x-a", data-shown="x-b". What is hidden is not sent.
        const blocks = select.form.querySelectorAll(`fieldset[data-shown^="${select.dataset.shows}-"]`);
        const sync = () => {
            if (target) target.hidden = !values.includes(select.value);
            blocks.forEach((block) => { block.hidden = block.disabled = block.dataset.shown !== `${select.dataset.shows}-${select.value}`; });
        };
        select.addEventListener('change', sync);
        sync();
    });
}

// Pages that show queue work load again until it is done.
function refreshWhileWorking() {
    const working = document.querySelector('[data-refresh]');
    if (working) setTimeout(() => location.reload(), Number(working.dataset.refresh) * 1000);
}
