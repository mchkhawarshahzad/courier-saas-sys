/**
 * A small client for the courier API. One file, Node 18 or newer, no packages. For servers only: a key does not belong in a web page.
 *
 *     import { Courier } from './courier.mjs';
 *     const courier = new Courier('https://COMPANY/api/v1', 'ck_...');
 *     const { data } = await courier.post('/shipments', {...}, { 'Idempotency-Key': 'order-1001' });
 *     await writeFile('label.pdf', await courier.get(`/shipments/${data.number}/label`, {}, 'application/pdf'));
 *
 * Requests that change something get an Idempotency-Key if you give none, and keep it when they are repeated, so nothing
 * is booked twice. Give your own (such as the order number) to be safe also when your program itself starts again.
 */
import { createHmac, randomUUID, timingSafeEqual } from 'node:crypto';

export class CourierError extends Error {
    constructor(message, status = 0, body = {}) {
        super(message);
        this.name = 'CourierError';
        this.status = status; // 0 when no answer came
        this.code = body.code ?? null; // such as "invalid"; made for programs
        this.errors = body.errors ?? {}; // what is wrong, by field
        this.requestId = body.request_id ?? null; // tell it to support
    }
}

export class Courier {
    #base;
    #key;
    #tries;

    constructor(base, key, tries = 4) {
        this.#base = base.replace(/\/+$/, '');
        this.#key = key;
        this.#tries = tries;
    }

    /** An object for JSON, a Buffer for a file. */
    get(path, query = {}, accept = 'application/json') {
        const text = new URLSearchParams(Object.entries(query).filter(([, v]) => v !== null && v !== undefined)).toString();
        return this.request('GET', path + (text ? `?${text}` : ''), null, { Accept: accept });
    }

    post(path, body = {}, headers = {}) {
        return this.request('POST', path, body, headers);
    }

    delete(path) {
        return this.request('DELETE', path);
    }

    /** All rows of a list, page by page: for await (const s of courier.each('/shipments')) */
    async *each(path, query = {}) {
        let cursor = null;
        do {
            const page = await this.get(path, { ...query, cursor });
            yield* page.data;
            cursor = page.next_cursor ?? null;
        } while (cursor !== null);
    }

    async request(method, path, body = null, headers = {}) {
        const all = { Accept: 'application/json', ...(method === 'POST' ? { 'Idempotency-Key': randomUUID() } : {}), ...headers, 'Content-Type': 'application/json', Authorization: `Bearer ${this.#key}` };

        for (let attempt = 1; ; attempt++) {
            let answer = null;
            let problem = null;
            let bytes = null;
            try {
                answer = await fetch(this.#base + path, { method, headers: all, body: body === null ? undefined : JSON.stringify(body), signal: AbortSignal.timeout(60_000) });
                bytes = Buffer.from(await answer.arrayBuffer());
            } catch (e) {
                problem = e;
                answer = null;
            }

            if (answer?.ok) return (answer.headers.get('content-type') ?? '').startsWith('application/json') ? JSON.parse(bytes.toString('utf8')) : bytes;

            const status = answer?.status ?? 0;
            let json = {};
            try { json = JSON.parse(bytes.toString('utf8')) ?? {}; } catch { /* not from the API itself */ }
            const busy = status === 0 || status === 429 || status >= 500 || json.code === 'still_running';
            const wait = Number(answer?.headers.get('retry-after') ?? 2 ** (attempt - 1));

            // A long wait, such as for the next month, is for you to decide.
            if (!busy || attempt >= this.#tries || wait > 90) throw new CourierError(json.message ?? problem?.message ?? `HTTP ${status}`, status, json);

            await new Promise((done) => setTimeout(done, wait * 1000 + Math.random() * 250));
        }
    }

    /**
     * Checks a webhook and gives its event, or throws. body is the text exactly as it arrived, before JSON.parse
     * (in Express: express.raw({ type: 'application/json' })). header is the header X-Courier-Signature.
     */
    static event(body, header, secret, tolerance = 300) {
        const m = /^t=(\d+),v1=([0-9a-f]{64})$/.exec(header ?? '');
        const right = m && createHmac('sha256', secret).update(`${m[1]}.`).update(body).digest();
        if (!m || !timingSafeEqual(right, Buffer.from(m[2], 'hex'))) throw new CourierError('The signature is wrong');
        if (Math.abs(Date.now() / 1000 - Number(m[1])) > tolerance) throw new CourierError('The event is too old');
        return JSON.parse(body.toString());
    }
}
