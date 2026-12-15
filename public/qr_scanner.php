<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
$user = require_authenticated_user();
if ($user['role'] === 'customer') {
    require_role('attendant');
}
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'parking_sessions.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'payments.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'reservations.php';
header('Cache-Control: no-store, private');

$settings = load_parkwise_system_settings($pdo);
expire_parkwise_reservations($pdo, $settings['reservation_grace_minutes']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $action = post_string('action');
    if ($action === 'scan') {
        $result = scan_attendant_qr_token(
            $pdo,
            post_string('qr_token'),
            (int) $user['user_id'],
            $settings['reservation_early_arrival_minutes'],
            $settings['reservation_grace_minutes']
        );
    } elseif ($action === 'confirm_entry') {
        $slotId = filter_var(post_string('slot_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $result = confirm_vehicle_entry(
            $pdo,
            post_string('qr_token'),
            $slotId === false ? 0 : (int) $slotId,
            (int) $user['user_id']
        );
    } elseif ($action === 'checkout') {
        $result = complete_session_checkout(
            $pdo,
            post_string('session_qr_token'),
            (int) $user['user_id'],
            post_string('payment_method'),
            post_string('amount_received')
        );
    } else {
        $result = [
            'ok' => false,
            'message' => 'Choose a valid scanner action.',
        ];
    }

    $_SESSION['scanner_flash'] = $result;
    redirect('qr_scanner.php');
}

$result = $_SESSION['scanner_flash'] ?? null;
unset($_SESSION['scanner_flash']);
if (!is_array($result)) {
    $result = null;
}

$availableSlots = [];
if (($result['ok'] ?? false) === true && ($result['type'] ?? '') === 'Vehicle') {
    $availableSlots = available_entry_slots($pdo);
}

$sessionQrDataUri = null;
if (is_string($result['session_qr_token'] ?? null)) {
    $sessionQrDataUri = qr_code_data_uri($result['session_qr_token']);
}

$host = is_string($_SERVER['HTTP_HOST'] ?? null)
    ? strtolower((string) parse_url('http://' . $_SERVER['HTTP_HOST'], PHP_URL_HOST))
    : '';
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$isLocalhost = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
$serverCameraAvailable = $isHttps || $isLocalhost;

$pageTitle = 'QR Scanner';
$adminLayout = $user['role'] === 'admin';
$adminSection = 'scanner';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<?php if ($adminLayout): ?>
<main class="admin-page-content">
<?php else: ?>
<main class="page-shell dashboard-shell scanner-page">
<?php endif; ?>
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow"><?= $adminLayout ? 'Admin · Parking operations' : 'Attendant · Parking operations' ?></p>
            <h1>Vehicle entry and exit</h1>
            <p>Scan a vehicle or reservation QR at entry. At exit, scan the active session QR or the vehicle QR to open payment and complete checkout.</p>
        </div>

        <?php if ($result !== null): ?>
            <?php $resultOk = ($result['ok'] ?? false) === true; ?>
            <div class="<?= $resultOk ? 'form-success' : 'form-error' ?> scanner-result<?= $resultOk ? ' scanner-result--valid' : ' scanner-result--invalid' ?>" role="<?= $resultOk ? 'status' : 'alert' ?>">
                <p><?= h((string) ($result['message'] ?? 'The scan could not be processed.')) ?></p>
                <?php if (isset($result['amount_received_cents'], $result['change_cents'], $result['payment_method'])): ?>
                    <p>Session #<?= (int) $result['session_id'] ?> ·
                        Received: PHP <?= h(parking_format_cents((int) $result['amount_received_cents'])) ?> ·
                        Method: <?= h((string) $result['payment_method']) ?> ·
                        Change: PHP <?= h(parking_format_cents((int) $result['change_cents'])) ?> ·
                        Exit: <?= h((string) $result['exit_time']) ?>
                    </p>
                    <a class="button button-secondary" href="payment_receipt.php?payment_id=<?= (int) $result['payment_id'] ?>">Download PDF receipt</a>
                <?php elseif (isset($result['session_id'], $result['plate_number'])): ?>
                    <p>Session #<?= (int) $result['session_id'] ?> · <?= h((string) $result['plate_number']) ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (($result['checkout_required'] ?? false) === true): ?>
            <section class="panel checkout-panel">
                <p class="eyebrow">Exit payment</p>
                <h2>Record payment and complete checkout</h2>
                <p>Current fee: <strong>PHP <?= h(parking_format_cents((int) $result['fee_cents'])) ?></strong>
                    · Rate: PHP <?= h(number_format((float) $result['hourly_rate'], 2)) ?> per hour</p>
                <form method="post" action="qr_scanner.php" class="checkout-form">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="checkout">
                    <input type="hidden" name="session_qr_token" value="<?= h((string) $result['token']) ?>">
                    <div class="field">
                        <label for="payment_method">Payment method</label>
                        <select id="payment_method" name="payment_method" required>
                            <option value="Cash">Cash</option>
                            <option value="GCash">GCash (manually verified)</option>
                            <option value="Card">Card (manually verified)</option>
                            <option value="Other">Other</option>
                        </select>
                        <span class="field-hint">No online payment gateway is connected. The attendant confirms the payment received.</span>
                    </div>
                    <div class="field">
                        <label for="amount_received">Amount received (PHP)</label>
                        <input id="amount_received" name="amount_received" type="number" inputmode="decimal"
                            min="<?= h(parking_cents_to_decimal((int) $result['fee_cents'])) ?>"
                            step="0.01" value="<?= h(parking_cents_to_decimal((int) $result['fee_cents'])) ?>"
                            required>
                        <span class="field-hint">Cash may be overpaid and change is calculated. Other methods require the exact fee.</span>
                    </div>
                    <button class="button button-primary" type="submit">Record payment and check out</button>
                </form>
            </section>
        <?php endif; ?>

        <section class="panel scanner-panel">
            <div class="scanner-section-heading">
                <div><p class="eyebrow">Camera scan</p><h2>Scan a ParkEase QR code</h2></div>
                <span class="scanner-secure-badge"><?= $serverCameraAvailable ? 'Camera ready on secure origin' : 'Manual token entry available' ?></span>
            </div>
            <p class="scanner-camera-message" data-camera-message role="status">
                <?php if (!$serverCameraAvailable): ?>
                    Camera scanning requires HTTPS or localhost. This page is not on a secure origin; use the manual token entry below or open it on HTTPS/localhost.
                <?php else: ?>
                    Allow camera access when prompted. If the camera is unavailable, enter the token manually below.
                <?php endif; ?>
            </p>
            <div class="scanner-camera-frame">
                <div id="qr-reader" class="scanner-reader" aria-label="QR camera reader"></div>
                <span class="scanner-frame-corner scanner-frame-corner--tl" aria-hidden="true"></span>
                <span class="scanner-frame-corner scanner-frame-corner--tr" aria-hidden="true"></span>
                <span class="scanner-frame-corner scanner-frame-corner--bl" aria-hidden="true"></span>
                <span class="scanner-frame-corner scanner-frame-corner--br" aria-hidden="true"></span>
            </div>
            <button class="button button-secondary scanner-stop-button" type="button" data-stop-scanner hidden>Stop camera</button>

            <form method="post" action="qr_scanner.php" class="scanner-token-form" data-scanner-form>
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="scan">
                <div class="field">
                    <label for="qr_token">Manual QR token</label>
                    <input id="qr_token" name="qr_token" type="text" inputmode="text"
                        maxlength="64" pattern="[A-Fa-f0-9]{64}" autocomplete="off"
                        placeholder="Paste the 64-character token" required>
                    <span class="field-hint">The scanner reads the token from the QR image. If the camera is unavailable, paste the token printed below the QR.</span>
                </div>
                <button class="button button-primary" type="submit">Validate token</button>
            </form>

            <?php if (($result['ok'] ?? false) === true && ($result['type'] ?? '') === 'Vehicle'): ?>
                <section class="scanner-entry-confirm">
                    <p class="eyebrow">Vehicle verified</p>
                    <h2><?= h((string) $result['plate_number']) ?> · <?= h((string) $result['vehicle_type']) ?></h2>
                    <?php if ($availableSlots === []): ?>
                        <div class="empty-state empty-state-compact"><h2>No available slots</h2><p>Clear a slot or end a current reservation before recording a walk-in entry.</p></div>
                    <?php else: ?>
                        <form method="post" action="qr_scanner.php">
                            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                            <input type="hidden" name="action" value="confirm_entry">
                            <input type="hidden" name="qr_token" value="<?= h((string) $result['token']) ?>">
                            <div class="field">
                                <label for="slot_id">Assign available parking slot</label>
                                <select id="slot_id" name="slot_id" required>
                                    <?php foreach ($availableSlots as $slot): ?>
                                        <option value="<?= (int) $slot['slot_id'] ?>"><?= h((string) $slot['location_name'] . ' · ' . ($slot['floor'] !== null ? (string) $slot['floor'] . ' · ' : '') . $slot['slot_number'] . ' · ' . $slot['slot_type']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button class="button button-primary" type="submit">Record vehicle entry</button>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php if ($sessionQrDataUri !== null): ?>
                <section class="scanner-session-qr">
                    <div><p class="eyebrow">Active session QR</p><h2>Session #<?= (int) $result['session_id'] ?></h2><p>Keep this session code for exit scanning. It expires after one year.</p></div>
                    <img src="<?= h($sessionQrDataUri) ?>" alt="Session QR code for session <?= (int) $result['session_id'] ?>">
                    <p class="scanner-token-value">Manual token: <code><?= h((string) $result['session_qr_token']) ?></code></p>
                </section>
            <?php endif; ?>
        </section>

        <section class="scanner-quick-links" aria-label="Parking operations">
            <a class="button button-secondary" href="parking_sessions.php">View parking sessions</a>
            <a class="button button-secondary" href="payments.php">View payments</a>
            <a class="button button-secondary" href="admin_reservations.php">View reservations</a>
        </section>
    </section>
</main>
<script src="assets/js/vendor/html5-qrcode.min.js"></script>
<script src="assets/js/qr-scanner.js" defer></script>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
