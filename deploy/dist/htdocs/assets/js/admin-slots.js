'use strict';

const locationSwitcher = document.getElementById('location-switcher');
locationSwitcher?.querySelector('select')?.addEventListener('change', () => locationSwitcher.submit());

const slotDialog = document.getElementById('slot-form-dialog');
const slotForm = document.getElementById('slot-form');
const slotAction = document.getElementById('slot-form-action');
const slotId = document.getElementById('slot-form-id');
const slotNumber = document.getElementById('slot-form-number');
const slotFloor = document.getElementById('slot-form-floor');
const slotType = document.getElementById('slot-form-type');
const slotStatus = document.getElementById('slot-form-status');
const slotTitle = document.getElementById('slot-form-title');
const slotSubmit = document.getElementById('slot-form-submit');
const locationFull = document.getElementById('slot-capacity')?.dataset.full === '1';
const bulkDialog = document.getElementById('bulk-form-dialog');
const removeDialog = document.getElementById('remove-dialog');
const bulkForm = document.getElementById('bulk-form');
const preview = document.getElementById('bulk-preview');

const showDialog = (dialog) => {
    if (dialog && !dialog.open) {
        dialog.showModal();
    }
};

document.querySelector('[data-open-slot-form]')?.addEventListener('click', () => {
    slotForm.reset();
    slotAction.value = 'add';
    slotId.value = '';
    slotTitle.textContent = 'Add slot';
    slotSubmit.textContent = 'Add slot';
    slotSubmit.disabled = locationFull;
    slotSubmit.setAttribute('aria-disabled', String(locationFull));
    showDialog(slotDialog);
    slotNumber.focus();
});

document.querySelector('[data-open-bulk-form]')?.addEventListener('click', () => {
    bulkForm.reset();
    updatePreview();
    showDialog(bulkDialog);
});

document.querySelectorAll('[data-edit-slot]').forEach((button) => {
    button.addEventListener('click', () => {
        slotAction.value = 'update';
        slotId.value = button.dataset.slotId;
        slotNumber.value = button.dataset.slotNumber;
        slotFloor.value = button.dataset.floor;
        slotType.value = button.dataset.slotType;
        slotStatus.value = button.dataset.status;
        slotTitle.textContent = `Edit slot ${button.dataset.slotNumber}`;
        slotSubmit.textContent = 'Save changes';
        slotSubmit.disabled = false;
        slotSubmit.setAttribute('aria-disabled', 'false');
        showDialog(slotDialog);
        slotNumber.focus();
    });
});

const removeSlotId = document.getElementById('remove-slot-id');
const removeConfirmation = document.getElementById('remove-confirmation');
const removeReasons = document.getElementById('remove-reasons');
const removeSubmit = document.getElementById('remove-submit');

document.querySelectorAll('[data-remove-slot]').forEach((button) => {
    button.addEventListener('click', () => {
        removeSlotId.value = button.dataset.slotId;
        removeConfirmation.textContent = `Remove slot ${button.dataset.slotNumber}?`;
        const reasons = [];
        if (button.dataset.status === 'Occupied') {
            reasons.push('This slot is Occupied.');
        }
        if (button.dataset.hasSessions === '1') {
            reasons.push('This slot has parking sessions.');
        }
        if (button.dataset.hasReservations === '1') {
            reasons.push('This slot has reservations.');
        }
        removeReasons.replaceChildren();
        reasons.forEach((reason) => {
            const item = document.createElement('li');
            item.textContent = `${reason} It cannot be removed.`;
            removeReasons.append(item);
        });
        removeReasons.hidden = reasons.length === 0;
        removeSubmit.disabled = reasons.length > 0;
        showDialog(removeDialog);
    });
});

document.querySelectorAll('[data-close-dialog]').forEach((button) => {
    button.addEventListener('click', () => button.closest('dialog')?.close());
});

document.querySelectorAll('dialog').forEach((dialog) => {
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });
});

const prefixInput = document.getElementById('bulk-prefix');
const startInput = document.getElementById('bulk-start');
const endInput = document.getElementById('bulk-end');

function updatePreview() {
    if (!prefixInput || !startInput || !endInput || !preview) {
        return;
    }
    const prefix = prefixInput.value.trim().toUpperCase();
    const startText = startInput.value;
    const endText = endInput.value;
    const start = Number.parseInt(startText, 10);
    const end = Number.parseInt(endText, 10);
    if (!startText || !endText || !Number.isInteger(start) || !Number.isInteger(end) || end < start) {
        preview.textContent = 'Enter a valid start and end number to preview.';
        return;
    }
    const width = Math.max(startText.length, endText.length);
    const formattedStart = String(start).padStart(width, '0');
    const formattedEnd = String(end).padStart(width, '0');
    preview.textContent = `${prefix}${formattedStart} to ${prefix}${formattedEnd} (${end - start + 1} slots)`;
}

[prefixInput, startInput, endInput].forEach((input) => {
    input?.addEventListener('input', updatePreview);
});

if (slotDialog?.hasAttribute('data-open-on-load')) {
    showDialog(slotDialog);
}
if (bulkDialog?.hasAttribute('data-open-on-load')) {
    updatePreview();
    showDialog(bulkDialog);
}
if (removeDialog?.hasAttribute('data-open-on-load')) {
    showDialog(removeDialog);
}
