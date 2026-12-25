// The first paint is handled by the inline script in the layout head.
export function startTheme() {
    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        const sync = () => button.setAttribute('aria-pressed', String(document.documentElement.dataset.bsTheme === 'dark'));
        sync();
        button.addEventListener('click', () => {
            const next = document.documentElement.dataset.bsTheme === 'dark' ? 'light' : 'dark';
            document.documentElement.dataset.bsTheme = next;
            localStorage.setItem('theme', next);
            sync();
        });
    });
}
