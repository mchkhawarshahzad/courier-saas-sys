import { t, load } from '../t';
import { onChange } from './live';

const leaflet = async () => { const [{ default: L }] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.css')]); return L; };
const base = (L, el, tiles) => { const map = L.map(el); L.tileLayer(tiles, { maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>' }).addTo(map); return map; };
const element = (tag, className, text) => Object.assign(document.createElement(tag), { className, textContent: text ?? '' });

export function startMaps() {
    const live = document.querySelector('[data-live-map]');
    const zone = document.querySelector('[data-zone-map]');
    if (live) {
        let show = () => {};
        onChange(() => show());
        liveMap(live).then((update) => { show = update; });
    }
    if (zone) zoneMap(zone);
    const way = document.querySelector('[data-way-map]');
    if (way) wayMap(way);
}

/** Where a rider went on one day, and where each result was saved. */
async function wayMap(el) {
    const L = await leaflet();
    const [points, places] = [JSON.parse(el.dataset.points), JSON.parse(el.dataset.places)];
    const map = base(L, el, el.dataset.tiles);
    if (points.length) L.polyline(points, { className: 'way-line' }).addTo(map);
    places.forEach((p) => L.circleMarker(p.at, { radius: 6, className: `pin-stop ${p.done ? '' : 'failed'}` }).bindTooltip(p.name.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]))).addTo(map));
    map.fitBounds(L.latLngBounds([...points, ...places.map((p) => p.at)]).pad(.15), { maxZoom: 16 });
}

async function liveMap(box) {
    const L = await leaflet();
    const map = base(L, box.querySelector('[data-map]'), box.dataset.tiles);
    const branches = JSON.parse(box.dataset.branches);
    const list = box.querySelector('[data-map-list]');
    const markers = new Map();
    const stops = L.layerGroup().addTo(map);
    let framed = false;
    branches.forEach((b) => L.marker(b.at, { icon: L.divIcon({ className: 'pin-branch', iconSize: [14, 14] }), interactive: false, keyboard: false, alt: b.name }).addTo(map));
    map.setView(branches[0]?.at ?? [20, 0], branches.length ? 11 : 2);

    // Riders at the same door stand side by side instead of on top of each other.
    const spread = () => {
        const taken = [];
        markers.forEach((marker) => {
            const at = map.latLngToLayerPoint(marker.getLatLng());
            const free = (x) => taken.every((p) => Math.abs(p.x - x) >= 36 || Math.abs(p.y - at.y) >= 36);
            const step = Array.from({ length: 41 }, (_, i) => (i % 2 ? 1 : -1) * Math.ceil(i / 2) * 36).find((s) => free(at.x + s)) ?? 0;
            taken.push({ x: at.x + step, y: at.y });
            const icon = marker.options.icon;
            if (icon.options.iconAnchor?.[0] !== 16 - step) marker.setIcon(L.divIcon({ ...icon.options, iconAnchor: [16 - step, 16] }));
        });
    };
    map.on('zoomend', spread);

    const update = async () => {
        const response = await load(box.dataset.url).catch(() => null);
        if (!response?.ok) return;
        const { at, riders } = await response.json();
        const here = new Set();
        stops.clearLayers();
        list.replaceChildren(...riders.map((r) => row(r, () => { if (r.at) map.setView(r.at, 15); })));
        riders.forEach((r) => {
            r.stops.forEach((s) => L.circleMarker(s, { radius: 4, className: 'pin-stop' }).addTo(stops));
            if (!r.at) return;
            here.add(r.id);
            const letters = r.name.split(/\s+/).slice(0, 2).map((w) => w[0]).join('');
            const icon = L.divIcon({ className: `pin-rider ${r.old ? 'old' : r.state}`, html: element('span', '', letters).outerHTML, iconSize: [32, 32] });
            const text = element('div');
            const link = Object.assign(element('a', '', r.name), { href: r.url });
            text.append(link, element('div', '', `${r.state_label}, ${r.seen}`), ...(r.next ? [element('div', '', t('Next: :place', { place: r.next }))] : []));
            const marker = markers.get(r.id) ?? L.marker(r.at, { title: r.name, alt: r.name, zIndexOffset: 1000 }).addTo(map);
            markers.set(r.id, marker.setLatLng(r.at).setIcon(icon).bindPopup(text));
        });
        markers.forEach((marker, id) => { if (!here.has(id)) { marker.remove(); markers.delete(id); } });
        box.querySelector('[data-map-none]').hidden = riders.length > 0;
        box.querySelector('[data-map-at]').textContent = new Date(at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        const seen = riders.filter((r) => r.at).map((r) => r.at);
        if (!framed && seen.length) { framed = true; map.fitBounds(L.latLngBounds([...seen, ...branches.map((b) => b.at)]).pad(.2), { maxZoom: 14 }); }
        spread();
    };
    await update();
    return update;
}

function row(rider, centre) {
    const item = document.createElement('li');
    const left = element('div', 'flex-grow-1');
    left.append(Object.assign(element('a', 'fw-medium', rider.name), { href: rider.url }));
    left.append(element('div', 'soft small', [rider.progress ? t(':n of :total stops', { n: rider.progress[0], total: rider.progress[1] }) : t('No run'), rider.next && t('Next: :place', { place: rider.next }), rider.seen ?? t('no position yet')].filter(Boolean).join(' · ')));
    const tag = element('span', `tag ${{ available: 'good', break: 'warn' }[rider.state] ?? 'mute'}`, rider.state_label);
    item.append(left, tag);
    if (rider.at) {
        const button = element('button', 'btn btn-icon');
        button.type = 'button';
        button.setAttribute('aria-label', t('Show :name on the map', { name: rider.name }));
        button.append(Object.assign(element('i', 'bi bi-crosshair'), { ariaHidden: 'true' }));
        button.addEventListener('click', centre);
        item.append(button);
    }
    return item;
}

async function zoneMap(el) {
    const L = await leaflet();
    const field = document.querySelector('[name="polygon"]');
    const map = base(L, el, el.dataset.tiles);
    let corners = JSON.parse(field.value || '[]');
    const shape = L.polygon(corners, { className: 'zone-shape' }).addTo(map);
    const dots = L.layerGroup().addTo(map);
    const draw = () => {
        shape.setLatLngs(corners);
        dots.clearLayers();
        corners.forEach((c) => L.circleMarker(c, { radius: 5, className: 'pin-stop' }).addTo(dots));
        field.value = JSON.stringify(corners);
    };
    if (corners.length > 2) map.fitBounds(shape.getBounds().pad(.2));
    else map.setView(el.dataset.centre ? JSON.parse(el.dataset.centre) : [20, 0], el.dataset.centre ? 12 : 2);
    map.on('click', (e) => { corners.push([Number(e.latlng.lat.toFixed(6)), Number(e.latlng.lng.toFixed(6))]); draw(); });
    document.querySelector('[data-zone-undo]').addEventListener('click', () => { corners.pop(); draw(); });
    document.querySelector('[data-zone-clear]').addEventListener('click', () => { corners = []; draw(); });
    draw();
}
