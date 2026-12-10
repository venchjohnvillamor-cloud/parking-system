'use strict';

const printQrButton = document.querySelector('[data-print-qr]');

if (printQrButton) {
    printQrButton.addEventListener('click', () => window.print());
}
