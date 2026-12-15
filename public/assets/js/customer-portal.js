'use strict';

const availabilityRoot = document.querySelector('[data-customer-availability]');
const availabilityMessage = availabilityRoot?.querySelector('[data-availability-message]');
const availabilityTotal = availabilityRoot?.querySelector('[data-availability-total]');
const availabilityLocations = availabilityRoot?.querySelector('[data-availability-locations]');
const availabilityUpdated = availabilityRoot?.querySelector('[data-availability-updated]');

const formatPhp = (cents) => `PHP ${(cents / 100).toLocaleString('en-PH', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
})}`;

if (availabilityRoot && availabilityMessage && availabilityTotal && availabilityLocations && availabilityUpdated) {
    const renderAvailability = (locations) => {
        availabilityLocations.replaceChildren();
        const totalAvailable = locations.reduce((total, location) => total + location.available_count, 0);
        availabilityTotal.textContent = `${totalAvailable} available`;

        if (locations.length === 0) {
            const emptyState = document.createElement('div');
            emptyState.className = 'empty-state';
            const heading = document.createElement('h2');
            heading.textContent = 'No active parking locations';
            const message = document.createElement('p');
            message.textContent = 'Active parking locations and their availability will appear here.';
            emptyState.append(heading, message);
            availabilityLocations.append(emptyState);
            return;
        }

        for (const location of locations) {
            const card = document.createElement('article');
            card.className = 'panel customer-location-card';
            const headingRow = document.createElement('div');
            headingRow.className = 'customer-location-heading';
            const titleGroup = document.createElement('div');
            const address = document.createElement('p');
            address.className = 'eyebrow';
            address.textContent = `${location.location_code} · ${location.address}`;
            const title = document.createElement('h3');
            title.textContent = location.location_name;
            titleGroup.append(address, title);
            const count = document.createElement('span');
            count.className = 'customer-availability-count';
            count.textContent = `${location.available_count} available of ${location.total_count}`;
            const status = document.createElement('span');
            status.className = 'customer-location-status';
            status.textContent = location.status;
            headingRow.append(titleGroup, status, count);
            card.append(headingRow);

            const meta = document.createElement('p');
            meta.className = 'customer-location-meta';
            meta.textContent = `${location.parking_type} · ${location.opening_time.slice(0, 5)}–${location.closing_time.slice(0, 5)} · ${location.capacity_count} / ${location.max_slots} slots`;
            card.append(meta);

            const reserveLink = document.createElement('a');
            reserveLink.className = 'table-link';
            reserveLink.href = `reservations.php?location_id=${encodeURIComponent(location.location_id)}`;
            reserveLink.textContent = 'Reserve a slot →';
            card.append(reserveLink);
            availabilityLocations.append(card);
        }
    };

    let refreshPending = false;
    const refreshAvailability = async () => {
        if (refreshPending || document.visibilityState === 'hidden') {
            return;
        }
        refreshPending = true;
        try {
            const response = await fetch(availabilityRoot.dataset.endpoint, {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) {
                throw new Error(`Availability request failed (${response.status}).`);
            }
            const data = await response.json();
            if (!Array.isArray(data.locations) || typeof data.updated_at !== 'string') {
                throw new Error('Availability response was invalid.');
            }
            renderAvailability(data.locations);
            availabilityUpdated.textContent = `Updated ${new Date(data.updated_at).toLocaleTimeString([], {
                hour: 'numeric',
                minute: '2-digit',
            })}.`;
            availabilityMessage.textContent = 'Availability refreshes automatically every 30 seconds.';
        } catch (error) {
            availabilityMessage.textContent = 'Live availability could not refresh. The displayed counts may be out of date.';
            console.error('ParkEase availability refresh failed:', error);
        } finally {
            refreshPending = false;
        }
    };

    refreshAvailability();
    window.setInterval(refreshAvailability, 30000);
    document.addEventListener('visibilitychange', refreshAvailability);
}

document.querySelectorAll('[data-session-timer]').forEach((sessionTimer) => {
    const durationElement = sessionTimer.querySelector('[data-session-duration]');
    const feeElement = sessionTimer.querySelector('[data-session-fee]');
    const entryTime = Number(sessionTimer.dataset.entryTime);
    const hourlyRateCents = Number(sessionTimer.dataset.hourlyRateCents);

    if (durationElement && Number.isFinite(entryTime)) {
        const updateSessionEstimate = () => {
            const elapsedSeconds = Math.max(0, Math.floor((Date.now() - entryTime) / 1000));
            const days = Math.floor(elapsedSeconds / 86400);
            const hours = Math.floor((elapsedSeconds % 86400) / 3600);
            const minutes = Math.floor((elapsedSeconds % 3600) / 60);
            const seconds = elapsedSeconds % 60;
            const durationPrefix = days > 0 ? `${days}d ` : '';
            durationElement.textContent = `${durationPrefix}${hours}h ${String(minutes).padStart(2, '0')}m ${String(seconds).padStart(2, '0')}s`;

            if (feeElement && Number.isFinite(hourlyRateCents)) {
                const billableHours = Math.ceil(elapsedSeconds / 3600);
                feeElement.textContent = formatPhp(billableHours * hourlyRateCents);
            }
        };
        updateSessionEstimate();
        window.setInterval(updateSessionEstimate, 1000);
    }
});
