// Quick search (Ctrl/Cmd+K or /) over pages, actions and records, and two-key shortcuts.
export function startPalette() {
    const dialog = document.getElementById('palette');
    if (!dialog) return;

    const input = dialog.querySelector('input');
    const list = dialog.querySelector('ul');
    const none = dialog.querySelector('p');
    const pages = JSON.parse(dialog.dataset.pages);
    let results = [];
    let selected = 0;
    let request;

    const render = () => {
        list.replaceChildren(...results.map((item, i) => {
            const li = document.createElement('li');
            li.id = `palette-${i}`;
            li.role = 'option';
            li.setAttribute('aria-selected', String(i === selected));
            const small = document.createElement('small');
            small.textContent = item.hint ?? '';
            li.append(item.label, small);
            li.addEventListener('click', () => location.assign(item.url));
            return li;
        }));
        none.hidden = results.length > 0;
        if (results.length) input.setAttribute('aria-activedescendant', `palette-${selected}`);
        else input.removeAttribute('aria-activedescendant');
        list.children[selected]?.scrollIntoView({ block: 'nearest' });
    };

    const search = async () => {
        const term = input.value.trim().toLowerCase();
        const local = pages.filter((p) => p.label.toLowerCase().includes(term));
        results = local;
        selected = 0;
        render();
        request?.abort();
        if (term.length < 2 || !dialog.dataset.search) return;

        request = new AbortController();
        try {
            const response = await fetch(`${dialog.dataset.search}?q=${encodeURIComponent(term)}`, {
                headers: { Accept: 'application/json' }, signal: request.signal,
            });
            if (!response.ok) return;
            results = [...local, ...(await response.json())];
            render();
        } catch (e) {
            if (e.name !== 'AbortError') throw e;
        }
    };

    let timer;
    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 120); });
    input.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            selected = (selected + (e.key === 'ArrowDown' ? 1 : -1) + results.length) % (results.length || 1);
            render();
        } else if (e.key === 'Enter' && results[selected]) {
            e.preventDefault();
            location.assign(results[selected].url);
        }
    });

    const open = () => { input.value = ''; search(); dialog.showModal(); };
    document.querySelectorAll('[data-palette-open]').forEach((b) => b.addEventListener('click', open));
    dialog.addEventListener('click', (e) => { if (e.target === dialog) dialog.close(); });

    const typing = (el) => el.closest('input, textarea, select, [contenteditable]');
    const shortcuts = new Map(pages.filter((p) => p.key).map((p) => [p.key, p.url]));
    let first = '';
    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            if (!dialog.open) open();
            return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey || typing(e.target) || document.querySelector('dialog[open], .modal.show')) return;
        if (e.key === '/') { e.preventDefault(); open(); return; }
        const url = shortcuts.get(`${first} ${e.key}`);
        if (url) { location.assign(url); return; }
        first = e.key;
        setTimeout(() => { first = ''; }, 900);
    });
}
