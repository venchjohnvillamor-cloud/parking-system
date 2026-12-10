<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('attendant');

$user = current_user();
$pageTitle = 'Attendant dashboard';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Attendant dashboard</p>
            <h1>Welcome, <?= h((string) $user['name']) ?>.</h1>
            <p>Review customer reservations and their scheduled arrival windows.</p>
        </div>
        <div class="placeholder-card">
            <h2>Reservation overview</h2>
            <p>Check reservations and their current status before handling arrivals.</p>
            <div class="dashboard-actions">
                <a class="button button-primary" href="qr_scanner.php">Open QR scanner</a>
                <a class="button button-secondary" href="parking_sessions.php">Parking sessions</a>
                <a class="button button-secondary" href="admin_reservations.php">View reservations</a>
            </div>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
