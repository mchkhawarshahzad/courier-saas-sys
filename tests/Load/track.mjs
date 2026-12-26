/*
 * Looks up tracking numbers as visitors do, and prints how long the pages took. Every number is asked for once, each
 * time by another visitor. The server must trust this machine as a proxy (TRUSTED_PROXIES=127.0.0.1).
 *
 *   node tests/Load/track.mjs numbers.txt http://127.0.0.1:8300 [visitors at once] [seconds]
 */
import { readFileSync } from 'node:fs';
import http from 'node:http';

const [file, base, together = '4', seconds = '60'] = process.argv.slice(2);
const list = readFileSync(file, 'utf8').trim().split('\n').map((l) => l.split(' '));
const { hostname, port } = new URL(base);
const agent = new http.Agent({ keepAlive: true, maxSockets: Number(together) });
const times = [];
let next = 0;
let wrong = 0;

const ask = ([host, number], i) => new Promise((resolve, reject) => {
    const began = performance.now();
    http.get({ hostname, port, agent, path: `/track?n=${number}`, headers: { Host: host, 'X-Forwarded-For': `10.${(i >> 16) & 255}.${(i >> 8) & 255}.${i & 255}` } }, (res) => {
        let body = '';
        res.on('data', (d) => { body += d; });
        res.on('end', () => {
            times.push(performance.now() - began);
            // A fast error is no success: the page must show this parcel.
            if (res.statusCode !== 200 || !body.includes(number) || !body.includes('timeline')) wrong++;
            resolve();
        });
    }).on('error', reject);
});

const end = Date.now() + Number(seconds) * 1000;
await Promise.all(Array.from({ length: Number(together) }, async () => {
    while (next < list.length && Date.now() < end) { const i = next++; await ask(list[i], i); }
}));
agent.destroy();

times.sort((a, b) => a - b);
const at = (p) => `${times[Math.min(times.length - 1, Math.ceil(times.length * p) - 1)].toFixed(1)} ms`;
console.log({ lookups: times.length, wrong, together: Number(together), median: at(0.5), p95: at(0.95), p99: at(0.99), longest: at(1) });
process.exitCode = wrong ? 1 : 0;
