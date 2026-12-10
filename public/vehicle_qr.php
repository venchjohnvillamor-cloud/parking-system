<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('customer');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'qr_tokens.php';
header('Cache-Control: no-store, private');

$customerId = (int) current_user()['user_id'];
$vehicleId = filter_var($_GET['vehicle_id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$vehicle = false;
$qrDataUri = null;
$qrToken = null;
$errors = [];

if ($vehicleId !== false) {
    $statement = $pdo->prepare(
        'SELECT vehicle_id, plate_number, vehicle_type, model, color
        FROM vehicles
        WHERE vehicle_id = :vehicle_id AND user_id = :user_id'
    );
    $statement->execute([
        'vehicle_id' => (int) $vehicleId,
        'user_id' => $customerId,
    ]);
    $vehicle = $statement->fetch();
}

if ($vehicle === false) {
    http_response_code(404);
} else {
    try {
        $qrToken = ensure_permanent_vehicle_qr_token($pdo, (int) $vehicle['vehicle_id'], $customerId);
        $qrDataUri = qr_code_data_uri($qrToken);
    } catch (VehicleQrConfigurationException $exception) {
        $errors[] = $exception->getMessage();
    }
}

$pageTitle = 'Vehicle QR code';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell vehicle-qr-page">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Customer account · Vehicle QR</p>
            <h1>Vehicle QR code</h1>
            <p>This permanent code identifies your vehicle. Keep it private and show it to an authorized PARKWISE attendant.</p>
        </div>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php elseif ($vehicle === false): ?>
            <div class="empty-state">
                <h2>Vehicle not found</h2>
                <p>This vehicle does not exist or is not part of your account.</p>
                <a class="button button-primary" href="vehicles.php">Back to my vehicles</a>
            </div>
        <?php else: ?>
            <section class="panel vehicle-qr-panel" aria-label="Permanent vehicle QR code">
                <div class="vehicle-qr-identity">
                    <p class="eyebrow"><?= h((string) $vehicle['vehicle_type']) ?></p>
                    <h2><?= h((string) $vehicle['plate_number']) ?></h2>
                    <?php if ($vehicle['model'] !== null && $vehicle['model'] !== ''): ?><p><?= h((string) $vehicle['model']) ?><?= $vehicle['color'] !== null && $vehicle['color'] !== '' ? ' · ' . h((string) $vehicle['color']) : '' ?></p><?php endif; ?>
                </div>
                <?php if (is_string($qrDataUri)): ?>
                    <img class="vehicle-qr-image" src="<?= h($qrDataUri) ?>" alt="Permanent PARKWISE QR code for vehicle <?= h((string) $vehicle['plate_number']) ?>">
                    <p class="scanner-token-value">Manual token: <code><?= h((string) $qrToken) ?></code></p>
                <?php endif; ?>
                <p class="vehicle-qr-note">This QR image is generated when you open this page. Only its hashed token is stored by PARKWISE.</p>
                <div class="vehicle-qr-actions">
                    <button class="button button-primary" type="button" data-print-qr>Print QR code</button>
                    <a class="button button-secondary" href="vehicles.php">Back to my vehicles</a>
                </div>
            </section>
        <?php endif; ?>
    </section>
</main>
<script src="assets/js/vehicle-qr.js" defer></script>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
