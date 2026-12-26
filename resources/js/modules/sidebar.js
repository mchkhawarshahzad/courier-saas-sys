export function startSidebar() {
    const root = document.documentElement;
    const side = document.getElementById('side');
    if (!side) return;

    const opener = document.querySelector('[data-side-open]');
    const show = (open) => {
        root.classList.toggle('side-shown', open);
        opener.setAttribute('aria-expanded', String(open));
        (open ? side.querySelector('a') : opener).focus();
    };
    opener.addEventListener('click', () => show(true));
    document.querySelector('.side-shade').addEventListener('click', () => show(false));
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && root.classList.contains('side-shown')) show(false);
    });

    const collapse = document.querySelector('[data-side-collapse]');
    const sync = () => collapse.setAttribute('aria-expanded', String(!root.classList.contains('side-collapsed')));
    sync();
    collapse.addEventListener('click', () => {
        const collapsed = root.classList.toggle('side-collapsed');
        localStorage.setItem('side', collapsed ? 'collapsed' : 'open');
        sync();
    });
}
