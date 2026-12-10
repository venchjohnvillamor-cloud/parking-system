'use strict';

const scannerForm = document.querySelector('[data-scanner-form]');
const scannerElement = document.getElementById('qr-reader');
const cameraMessage = document.querySelector('[data-camera-message]');
const stopScannerButton = document.querySelector('[data-stop-scanner]');
const tokenInput = document.getElementById('qr_token');

if (scannerForm && scannerElement && cameraMessage && tokenInput) {
    const localHosts = ['localhost', '127.0.0.1', '::1'];
    const isSecureOrigin = window.isSecureContext || localHosts.includes(window.location.hostname);
    let scanner = null;

    const showCameraMessage = (message) => {
        cameraMessage.textContent = message;
        cameraMessage.hidden = false;
    };

    if (!isSecureOrigin) {
        showCameraMessage('Camera access is blocked on this HTTP address. Use HTTPS or localhost, or paste the token manually.');
    } else if (typeof window.Html5Qrcode !== 'function') {
        showCameraMessage('The QR scanner library could not be loaded. Paste the token manually to continue.');
    } else {
        scanner = new window.Html5Qrcode('qr-reader');
        const scanConfig = {
            fps: 10,
            qrbox: { width: 240, height: 240 },
            aspectRatio: 1,
        };

        scanner.start(
            { facingMode: 'environment' },
            scanConfig,
            async (decodedText) => {
                tokenInput.value = decodedText.trim();
                showCameraMessage('QR detected. Validating the token now.');
                try {
                    await scanner.stop();
                    scannerElement.hidden = true;
                    scannerForm.requestSubmit();
                } catch (error) {
                    showCameraMessage('QR detected, but the camera could not stop cleanly. Press Validate token to continue.');
                }
            },
            () => {}
        ).then(() => {
            if (stopScannerButton) {
                stopScannerButton.hidden = false;
            }
        }).catch((error) => {
            showCameraMessage('Camera could not start. Check browser permission and HTTPS/localhost, or paste the token manually.');
            console.error('PARKWISE camera start failed:', error);
        });

        if (stopScannerButton) {
            stopScannerButton.addEventListener('click', async () => {
                try {
                    if (scanner && scanner.isScanning) {
                        await scanner.stop();
                    }
                    scannerElement.hidden = true;
                    stopScannerButton.hidden = true;
                    showCameraMessage('Camera stopped. Paste the token manually or reload to scan again.');
                } catch (error) {
                    showCameraMessage('The camera could not stop. Reload this page before trying another scan.');
                    console.error('PARKWISE camera stop failed:', error);
                }
            });
        }
    }
}
