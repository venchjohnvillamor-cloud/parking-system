<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');

$dashboardStatement = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_slots,
        COALESCE(SUM(CASE WHEN status = 'Available' THEN 1 ELSE 0 END), 0) AS available_slots,
        COALESCE(SUM(CASE WHEN status = 'Occupied' THEN 1 ELSE 0 END), 0) AS occupied_slots,
        (
            SELECT COALESCE(SUM(amount), 0)
            FROM payments
            WHERE payment_status = 'Paid'
              AND created_at >= CURDATE()
              AND created_at < CURDATE() + INTERVAL 1 DAY
        ) AS today_revenue
    FROM parking_slots"
);
$dashboardStatement->execute();
$dashboardStats = $dashboardStatement->fetch();
if ($dashboardStats === false) {
    throw new RuntimeException('Unable to load the dashboard totals.');
}
$user = current_user();
$pageTitle = 'Dashboard';
$adminLayout = true;
$adminSection = 'dashboard';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">PARKWISE overview</p>
        <h1>Welcome, <?= h((string) $user['name']) ?>.</h1>
        <p>Current parking capacity and paid revenue for your locations.</p>
    </section>
    <section class="admin-stat-grid" aria-label="Parking overview">
        <article class="admin-stat-card">
            <span>Total slots</span>
            <strong><?= number_format((int) $dashboardStats['total_slots']) ?></strong>
            <small>Across all locations</small>
        </article>
        <article class="admin-stat-card">
            <span>Available</span>
            <strong><?= number_format((int) $dashboardStats['available_slots']) ?></strong>
            <small>Ready for parking</small>
        </article>
        <article class="admin-stat-card">
            <span>Occupied</span>
            <strong><?= number_format((int) $dashboardStats['occupied_slots']) ?></strong>
            <small>Currently marked occupied</small>
        </article>
        <article class="admin-stat-card admin-stat-card-revenue">
            <span>Today's revenue</span>
            <strong>₱<?= number_format((float) $dashboardStats['today_revenue'], 2) ?></strong>
            <small>Paid transactions only</small>
        </article>
    </section>
    <?php if ((int) $dashboardStats['total_slots'] === 0 && (float) $dashboardStats['today_revenue'] === 0.0): ?>
        <div class="empty-state admin-empty-state">
            <span class="empty-state-icon" aria-hidden="true">P</span>
            <h2>No parking data yet</h2>
            <p>Add a parking location and its slots to begin managing capacity. Revenue will appear after paid transactions are recorded.</p>
            <a class="button button-primary" href="admin_locations.php">Add a location</a>
        </div>
    <?php endif; ?>
    <section class="admin-quick-links" aria-label="Administration shortcuts">
        <a class="admin-quick-link" href="admin_locations.php"><span>01</span><strong>Parking locations</strong><small>Manage addresses and lot images</small></a>
        <a class="admin-quick-link" href="admin_slots.php"><span>02</span><strong>Parking slots</strong><small>Set slot types, statuses, and layout</small></a>
        <a class="admin-quick-link" href="admin_staff.php"><span>03</span><strong>User management</strong><small>Create attendant accounts</small></a>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
