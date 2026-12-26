// Push messages in this browser: [data-push] holds the public key of the platform.
export function startPush() {
    const box = document.querySelector('[data-push]');
    if (!box || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
    const button = box.querySelector('button');
    const note = box.querySelector('[role="status"]');
    const say = (text) => { note.textContent = text; note.hidden = false; };
    const key = Uint8Array.from(atob(box.dataset.push.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
    const call = async (method, body) => {
        const r = await fetch(box.dataset.pushUrl, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }, body: JSON.stringify(body) });
        const answer = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(answer.message ?? `Error ${r.status}`);
        return answer.message;
    };
    let current = null;
    const show = () => { button.textContent = current ? box.dataset.off : box.dataset.on; box.hidden = false; };

    navigator.serviceWorker.register('/push-sw.js').then(async (worker) => {
        current = await worker.pushManager.getSubscription();
        show();
        button.addEventListener('click', async () => {
            button.disabled = true;
            try {
                if (current) {
                    const message = await call('DELETE', { endpoint: current.endpoint });
                    await current.unsubscribe();
                    current = null;
                    say(message);
                } else if ((await Notification.requestPermission()) !== 'granted') {
                    say(box.dataset.blocked);
                } else {
                    const fresh = await worker.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
                    try { say(await call('POST', fresh.toJSON())); current = fresh; } catch (e) { await fresh.unsubscribe(); throw e; }
                }
            } catch (e) { say(e.message); }
            show();
            button.disabled = false;
        });
    }).catch(() => {});
}
