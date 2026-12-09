'use strict';

const lotCanvas = document.getElementById('lot-editor-canvas');
const placementForm = document.getElementById('lot-placement-form');
const placementDraft = document.getElementById('lot-placement-draft');
const positionXInput = document.getElementById('placement-pos-x');
const positionYInput = document.getElementById('placement-pos-y');
const widthInput = document.getElementById('placement-width');
const heightInput = document.getElementById('placement-height');
const placementViewport = document.getElementById('lot-placement-viewport');
const zoomToggle = document.getElementById('lot-zoom-toggle');

if (
    lotCanvas
    && placementForm
    && placementDraft
    && positionXInput
    && positionYInput
    && widthInput
    && heightInput
) {
    let pointerStart = null;
    let hasPlaced = positionXInput.value !== '' && positionYInput.value !== '';

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
    const numericInputValue = (input, fallback) => {
        const value = Number.parseFloat(input.value);
        return Number.isFinite(value) && value > 0 ? value : fallback;
    };

    const updateDraft = (centerX, centerY, width, height, savePosition) => {
        const safeWidth = Number(clamp(width, 0.5, 100).toFixed(2));
        const safeHeight = Number(clamp(height, 0.5, 100).toFixed(2));
        const minX = Math.ceil((safeWidth / 2) * 100) / 100;
        const maxX = Math.floor((100 - safeWidth / 2) * 100) / 100;
        const minY = Math.ceil((safeHeight / 2) * 100) / 100;
        const maxY = Math.floor((100 - safeHeight / 2) * 100) / 100;
        const safeX = clamp(Number(centerX.toFixed(2)), minX, maxX);
        const safeY = clamp(Number(centerY.toFixed(2)), minY, maxY);

        placementDraft.style.left = `${safeX.toFixed(2)}%`;
        placementDraft.style.top = `${safeY.toFixed(2)}%`;
        placementDraft.style.width = `${safeWidth.toFixed(2)}%`;
        placementDraft.style.height = `${safeHeight.toFixed(2)}%`;
        widthInput.value = safeWidth.toFixed(2);
        heightInput.value = safeHeight.toFixed(2);

        if (savePosition) {
            positionXInput.value = safeX.toFixed(2);
            positionYInput.value = safeY.toFixed(2);
            hasPlaced = true;
        }
    };

    const pointerPosition = (event) => {
        const bounds = lotCanvas.getBoundingClientRect();
        return {
            x: clamp(((event.clientX - bounds.left) / bounds.width) * 100, 0, 100),
            y: clamp(((event.clientY - bounds.top) / bounds.height) * 100, 0, 100),
            width: bounds.width,
            height: bounds.height,
        };
    };

    lotCanvas.addEventListener('pointerdown', (event) => {
        if (event.button !== undefined && event.button !== 0) {
            return;
        }
        event.preventDefault();
        pointerStart = pointerPosition(event);
        lotCanvas.setPointerCapture(event.pointerId);
    });

    lotCanvas.addEventListener('pointerup', (event) => {
        if (pointerStart === null) {
            return;
        }

        const end = pointerPosition(event);
        const deltaX = Math.abs(end.x - pointerStart.x);
        const deltaY = Math.abs(end.y - pointerStart.y);
        const dragged = deltaX * pointerStart.width / 100 > 6 || deltaY * pointerStart.height / 100 > 6;

        if (dragged) {
            const left = Math.min(pointerStart.x, end.x);
            const top = Math.min(pointerStart.y, end.y);
            const defaultWidth = numericInputValue(widthInput, 8);
            const defaultHeight = numericInputValue(heightInput, 12);
            const width = deltaX >= 0.5 ? deltaX : defaultWidth;
            const height = deltaY >= 0.5 ? deltaY : defaultHeight;
            const centerX = deltaX >= 0.5 ? left + deltaX / 2 : end.x;
            const centerY = deltaY >= 0.5 ? top + deltaY / 2 : end.y;
            updateDraft(centerX, centerY, width, height, true);
        } else {
            updateDraft(
                end.x,
                end.y,
                numericInputValue(widthInput, 8),
                numericInputValue(heightInput, 12),
                true
            );
        }

        pointerStart = null;
    });

    lotCanvas.addEventListener('pointercancel', () => {
        pointerStart = null;
    });

    [widthInput, heightInput].forEach((input) => {
        input.addEventListener('input', () => {
            const currentX = Number.parseFloat(positionXInput.value || '50');
            const currentY = Number.parseFloat(positionYInput.value || '50');
            updateDraft(
                Number.isFinite(currentX) ? currentX : 50,
                Number.isFinite(currentY) ? currentY : 50,
                numericInputValue(widthInput, 8),
                numericInputValue(heightInput, 12),
                hasPlaced
            );
        });
    });

    placementForm.addEventListener('submit', (event) => {
        if (!hasPlaced) {
            event.preventDefault();
            lotCanvas.focus();
            window.alert('Tap or drag on the lot picture to place this slot before saving.');
        }
    });
}

if (placementViewport && zoomToggle) {
    zoomToggle.addEventListener('click', () => {
        const isZoomed = placementViewport.classList.toggle('is-zoomed');
        zoomToggle.setAttribute('aria-pressed', String(isZoomed));
        zoomToggle.textContent = isZoomed ? 'Fit picture' : 'Zoom picture';
    });
}
