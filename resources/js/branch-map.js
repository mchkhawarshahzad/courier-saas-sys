import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

export function drawMap(el) {
    const branches = JSON.parse(el.dataset.branches);
    el.hidden = false;
    const map = L.map(el, { scrollWheelZoom: false });
    L.tileLayer(el.dataset.tiles, { maxZoom: 18, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>' }).addTo(map);
    const icon = L.divIcon({ className: 'w-pin', iconSize: [18, 18] });
    const markers = branches.map((b) => {
        const text = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = b.name;
        text.append(name, document.createElement('br'), b.address);
        return L.marker([b.lat, b.lng], { icon, alt: b.name, title: b.name }).bindPopup(text).addTo(map);
    });
    map.fitBounds(L.featureGroup(markers).getBounds().pad(0.2), { maxZoom: 13 });
}
