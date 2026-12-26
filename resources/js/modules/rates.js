// Every carrier is asked on its own, and each answer takes its place by price as soon as it is there.
export function startRates() {
    document.querySelectorAll('[data-rates]').forEach((body) => {
        const price = (row) => (row.dataset.load ? Infinity : row.dataset.sort === 'last' ? Number.MAX_VALUE : Number(row.dataset.sort));
        const order = () => [...body.rows].sort((a, b) => price(a) - price(b)).forEach((row) => body.append(row));
        body.querySelectorAll('[data-load]').forEach(async (row) => {
            try {
                const response = await fetch(row.dataset.load, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
                if (!response.ok || response.redirected) throw new Error();
                const part = document.createElement('template');
                part.innerHTML = await response.text();
                row.replaceWith(part.content);
            } catch {
                row.cells[1].textContent = body.dataset.failed;
                row.removeAttribute('data-load');
                row.dataset.sort = 'last';
            }
            order();
        });
    });
}
