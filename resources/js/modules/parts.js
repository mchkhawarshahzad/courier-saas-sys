// Regions marked data-part are read again from the server and put in place, so a page follows what happens without loading again.
let running = null;

// What somebody is typing, or has typed and not sent yet, stays.
const touched = (field) => (field.matches('[type=checkbox], [type=radio]') ? field.checked !== field.defaultChecked
    : field.matches('select') ? [...field.options].some((o) => o.selected !== o.defaultSelected) && field.selectedIndex > 0
        : field.type !== 'hidden' && field.value !== field.defaultValue);
const busy = (el) => (el.contains(document.activeElement) && document.activeElement.matches('input, select, textarea')) || [...el.querySelectorAll('input, select, textarea')].some(touched);

export function refreshParts(only = '[data-part]') {
    running ??= fetch(location.href, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } }).then(async (response) => {
        if (!response.ok || response.redirected) return;
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        document.querySelectorAll(only).forEach((el) => {
            const fresh = page.querySelector(`[data-part="${el.dataset.part}"]`);
            if (fresh && !busy(el) && fresh.innerHTML !== el.innerHTML) el.innerHTML = fresh.innerHTML;
        });
    }).catch(() => {}).finally(() => { running = null; });
    return running;
}
