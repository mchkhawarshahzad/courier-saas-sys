import { refreshParts } from './parts';

const listeners = new Set();
export const onChange = (listener) => listeners.add(listener);

// Listens to the company's channel. Until it is connected, or without one, the page asks every 20 seconds.
export function startLive() {
    const parts = document.querySelector('[data-part][data-live]');
    if (parts) onChange(() => refreshParts('[data-part][data-live]'));
    if (!listeners.size) return;

    let connected = false;
    let last = Date.now();
    let timer = null;
    const tell = () => { clearTimeout(timer); timer = setTimeout(() => { last = Date.now(); if (!document.hidden) listeners.forEach((l) => l()); }, 400); };

    setInterval(() => { if (!document.hidden && Date.now() - last > (connected ? 120000 : 20000)) tell(); }, 5000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) tell(); });

    const settings = document.querySelector('meta[name="live"]');
    if (settings) connect(JSON.parse(settings.content), tell, (on) => { connected = on; }).catch(() => {});
}

async function connect({ key, path, port, channel, auth }, tell, state) {
    const [{ default: Echo }, { default: Pusher }] = await Promise.all([import('laravel-echo'), import('pusher-js')]);
    const secure = location.protocol === 'https:';
    const at = Number(port || location.port || (secure ? 443 : 80));
    const echo = new Echo({
        broadcaster: 'reverb', Pusher, key, wsHost: location.hostname, wsPort: at, wssPort: at, wsPath: path || '', forceTLS: secure, enabledTransports: ['ws', 'wss'], authEndpoint: auth,
        auth: { headers: { 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') } },
    });
    echo.private(channel).listen('.changed', tell).subscribed(() => { state(true); document.documentElement.dataset.live = 'on'; });
    echo.connector.pusher.connection.bind('state_change', ({ current }) => { if (current !== 'connected') { state(false); delete document.documentElement.dataset.live; } });
}
