'use strict';

const mapDataElement = document.getElementById('parking-location-map-data');
if (mapDataElement && !window.L) {
    throw new Error('Leaflet did not load; location maps cannot be displayed.');
}

if (mapDataElement) {
    const locations = JSON.parse(mapDataElement.textContent || '[]');
    L.Icon.Default.mergeOptions({
        iconRetinaUrl: 'assets/leaflet/images/marker-icon-2x.png',
        iconUrl: 'assets/leaflet/images/marker-icon.png',
        shadowUrl: 'assets/leaflet/images/marker-shadow.png',
    });

    locations.forEach((location) => {
        const element = document.getElementById(`location-map-${location.id}`);
        if (!element) {
            return;
        }

        const hasCoordinates = Number.isFinite(location.latitude) && Number.isFinite(location.longitude);
        const center = hasCoordinates ? [location.latitude, location.longitude] : [7.0648306, 125.6080623];
        const map = L.map(element, { scrollWheelZoom: false }).setView(center, hasCoordinates ? 15 : 12);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>',
        }).addTo(map);

        if (hasCoordinates) {
            L.marker(center).addTo(map);
        }

        window.setTimeout(() => map.invalidateSize(), 0);
    });
}
