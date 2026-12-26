import { t, send } from '../t';

export function startHandOver() {
    document.querySelectorAll('[data-signature]').forEach(signature);
    document.addEventListener('change', (e) => { if (e.target.matches?.('input[type="file"][data-shrink]')) shrink(e.target); });
    partial();
    position();
    follow();
}

function signature(box) {
    const canvas = box.querySelector('canvas');
    const field = box.querySelector('input');
    const pen = canvas.getContext('2d');
    let last = null;

    const clear = () => { pen.clearRect(0, 0, canvas.width, canvas.height); field.value = ''; box.classList.remove('signed'); };
    const at = (e) => { const r = canvas.getBoundingClientRect(); return [(e.clientX - r.left) * canvas.width / r.width, (e.clientY - r.top) * canvas.height / r.height]; };
    const line = (to) => { pen.beginPath(); pen.moveTo(...last); pen.lineTo(...to); pen.stroke(); last = to; };

    Object.assign(pen, { lineWidth: 5, lineCap: 'round', lineJoin: 'round', strokeStyle: '#14222a' });
    canvas.addEventListener('pointerdown', (e) => { e.preventDefault(); canvas.setPointerCapture(e.pointerId); last = at(e); line([last[0] + .1, last[1]]); box.classList.add('signed'); });
    canvas.addEventListener('pointermove', (e) => { if (last) line(at(e)); });
    ['pointerup', 'pointercancel'].forEach((name) => canvas.addEventListener(name, () => {
        if (!last) return;
        last = null;
        const sheet = Object.assign(document.createElement('canvas'), { width: canvas.width, height: canvas.height });
        const flat = sheet.getContext('2d');
        flat.fillStyle = '#fff';
        flat.fillRect(0, 0, sheet.width, sheet.height);
        flat.drawImage(canvas, 0, 0);
        field.value = sheet.toDataURL('image/png');
    }));
    box.querySelector('[data-signature-clear]').addEventListener('click', clear);
}

// A phone photo is far larger than anybody needs, and slow to send from the road.
async function shrink(input) {
    const file = input.files[0];
    if (!file || file.size < 900_000 || !file.type.startsWith('image/')) return;
    try {
        const image = await createImageBitmap(file);
        const scale = Math.min(1, 1600 / Math.max(image.width, image.height));
        const canvas = Object.assign(document.createElement('canvas'), { width: Math.round(image.width * scale), height: Math.round(image.height * scale) });
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((done) => { canvas.toBlob(done, 'image/jpeg', .82); });
        if (!blob || input.files[0] !== file) return;
        const list = new DataTransfer();
        list.items.add(new File([blob], file.name.replace(/\.\w+$/, '.jpg'), { type: 'image/jpeg' }));
        input.files = list.files;
    } catch { /* The original goes up as it is. */ }
}

// Opening "Not all pieces are taken" makes it a partial delivery.
function partial() {
    document.querySelectorAll('[data-partial]').forEach((details) => {
        const field = details.querySelector('[name="partial"]');
        const sync = () => { field.value = details.open ? '1' : '0'; };
        details.addEventListener('toggle', sync);
        sync();
    });
}

function fill([latitude, longitude]) {
    document.querySelectorAll('[data-latitude]').forEach((el) => { el.value = latitude; el.defaultValue = latitude; });
    document.querySelectorAll('[data-longitude]').forEach((el) => { el.value = longitude; el.defaultValue = longitude; });
}

const place = (p) => [p.coords.latitude.toFixed(7), p.coords.longitude.toFixed(7)];

// Riders always send their place with a result. Staff are asked only when the company requires it.
function position() {
    const state = document.querySelector('[data-position-state]');
    if (!document.querySelector('[data-latitude]') || !(state || document.body.classList.contains('rider'))) return;
    const say = (text) => { if (state) state.textContent = text; };
    if (!navigator.geolocation) { say(t('This browser cannot find your position.')); return; }
    navigator.geolocation.getCurrentPosition((p) => { fill(place(p)); say(t('Your position is saved with the delivery.')); },
        () => say(t('Your position was not found. Allow this page to use your location, then load it again.')), { enableHighAccuracy: true, timeout: 20000, maximumAge: 30000 });
}

// While a run is open on the phone, the branch sees where the rider is.
function follow() {
    const box = document.querySelector('[data-follow]');
    if (!box || !navigator.geolocation) return;
    let sent = 0;
    navigator.geolocation.watchPosition((p) => {
        const [latitude, longitude] = place(p);
        fill([latitude, longitude]);
        if (Date.now() - sent < 45000) return;
        sent = Date.now();
        send(box.dataset.follow, { latitude, longitude }).catch(() => {});
    }, () => {}, { enableHighAccuracy: true, maximumAge: 15000 });
}
