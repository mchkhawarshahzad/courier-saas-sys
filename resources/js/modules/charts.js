// Charts are drawn by the server. This adds the tooltip for pointer and keyboard.
export function startCharts() {
    const marks = document.querySelectorAll('[data-tip]');
    if (!marks.length) return;
    const tip = document.createElement('div');
    tip.className = 'chart-tip';
    tip.hidden = true;
    document.body.append(tip);

    const show = (mark) => {
        tip.textContent = mark.dataset.tip;
        tip.hidden = false;
        const at = (mark.querySelector('.bar') ?? mark).getBoundingClientRect();
        const own = tip.getBoundingClientRect();
        tip.style.left = `${Math.max(8, Math.min(innerWidth - own.width - 8, at.left + at.width / 2 - own.width / 2))}px`;
        tip.style.top = `${Math.max(8, at.top - own.height - 8)}px`;
    };
    const hide = () => { tip.hidden = true; };
    marks.forEach((mark) => {
        mark.addEventListener('pointerenter', () => show(mark));
        mark.addEventListener('pointerleave', hide);
        mark.addEventListener('focus', () => show(mark));
        mark.addEventListener('blur', hide);
    });
}
