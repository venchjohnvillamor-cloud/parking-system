<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('attendant');

$user = current_user();
$pageTitle = 'Attendant dashboard';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Attendant dashboard</p>
            <h1>Welcome, <?= h((string) $user['name']) ?>.</h1>
            <p>Review customer reservations and their scheduled arrival windows.</p>
        </div>
        <div class="attendant-quick-actions" aria-label="Parking actions">
            <a class="attendant-action attendant-action--primary" href="qr_scanner.php">
                <span><i class="bi bi-qr-code-scan" aria-hidden="true"></i></span>
                <strong>Check in</strong>
                <small>Scan a vehicle or reservation</small>
            </a>
            <a class="attendant-action" href="qr_scanner.php">
                <span><i class="bi bi-box-arrow-right" aria-hidden="true"></i></span>
                <strong>Check out</strong>
                <small>Scan an active session QR</small>
            </a>
            <a class="attendant-action" href="parking_sessions.php">
                <span><i class="bi bi-credit-card" aria-hidden="true"></i></span>
                <strong>Record payment</strong>
                <small>Review sessions and checkout</small>
            </a>
        </div>
        <section class="attendant-today-card">
            <div>
                <span class="attendant-today-icon"><i class="bi bi-calendar-day" aria-hidden="true"></i></span>
                <div><h2>Today's sessions</h2><p>Review current and completed parking sessions.</p></div>
            </div>
            <a class="button button-secondary" href="parking_sessions.php">View sessions <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </section>
    </section>
</main>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
