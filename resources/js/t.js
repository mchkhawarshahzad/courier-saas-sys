// Texts of the current language, when it is not English. The page embeds them (see x-script-texts).
const el = document.getElementById('texts');
const texts = el ? JSON.parse(el.textContent) : {};

export const t = (text, values = {}) => Object.entries(values).reduce((s, [key, value]) => s.replaceAll(`:${key}`, value), texts[text] ?? text);

const headers = () => ({ Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') });

export const send = (url, body, { method = 'POST', signal } = {}) => fetch(url, {
    method, signal, body: body instanceof FormData ? body : JSON.stringify(body),
    headers: body instanceof FormData ? headers() : { ...headers(), 'Content-Type': 'application/json' },
});
export const load = (url, signal) => fetch(url, { headers: headers(), signal });
export const firstErrors = (body) => Object.fromEntries(Object.entries(body.errors ?? {}).map(([key, list]) => [key, list[0]]));
