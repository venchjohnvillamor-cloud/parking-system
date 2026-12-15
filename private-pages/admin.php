<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'system_settings.php';
require_role('admin');

$maxSlotsPerLocation = load_parkwise_system_settings($pdo)['max_slots_per_location'];
$dashboardStatement = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_slots,
        COALESCE(SUM(CASE WHEN status = 'Available' THEN 1 ELSE 0 END), 0) AS available_slots,
        COALESCE(SUM(CASE WHEN status = 'Occupied' THEN 1 ELSE 0 END), 0) AS occupied_slots,
        (
            SELECT COALESCE(SUM(amount), 0)
            FROM payments
            WHERE payment_status = 'Paid'
              AND created_at >= CAST(CURRENT_DATE AS TIMESTAMP)
              AND created_at < CAST(CURRENT_DATE AS TIMESTAMP) + INTERVAL '1 day'
        ) AS today_revenue
    FROM parking_slots"
);
$dashboardStatement->execute();
$dashboardStats = $dashboardStatement->fetch();
if ($dashboardStats === false) {
    throw new RuntimeException('Unable to load the dashboard totals.');
}
$locationCardsQuery = $pdo->prepare(
    "SELECT l.location_id, l.location_name, l.location_code, l.address,
        l.parking_type, l.opening_time, l.closing_time, l.status,
        COUNT(s.slot_id) AS total_slots,
        COALESCE(SUM(CASE WHEN s.status <> 'Maintenance' THEN 1 ELSE 0 END), 0) AS usable_slots,
        COALESCE(SUM(CASE WHEN s.status = 'Available' THEN 1 ELSE 0 END), 0) AS available_slots,
        COALESCE(SUM(CASE WHEN s.status = 'Occupied' THEN 1 ELSE 0 END), 0) AS occupied_slots
    FROM parking_locations AS l
    LEFT JOIN parking_slots AS s ON s.location_id = l.location_id
    GROUP BY l.location_id, l.location_name, l.location_code, l.address,
        l.parking_type, l.opening_time, l.closing_time, l.status
    ORDER BY l.location_name, l.location_id"
);
$locationCardsQuery->execute();
$locationCards = $locationCardsQuery->fetchAll();
$user = current_user();
$pageTitle = 'Dashboard';
$adminLayout = true;
$adminSection = 'dashboard';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">ParkEase overview</p>
        <h1>Welcome, <?= h((string) $user['name']) ?>.</h1>
        <p>Current parking capacity and paid revenue for your locations.</p>
    </section>
    <section class="admin-stat-grid" aria-label="Parking overview">
        <article class="admin-stat-card">
            <span class="pw-stat-icon" aria-hidden="true"><i class="bi bi-grid-3x3-gap"></i></span>
            <span class="pw-stat-label">Total slots</span>
            <strong class="pw-stat-value"><?= number_format((int) $dashboardStats['total_slots']) ?></strong>
            <small>Across all locations</small>
        </article>
        <article class="admin-stat-card">
            <span class="pw-stat-icon" aria-hidden="true"><i class="bi bi-check-circle"></i></span>
            <span class="pw-stat-label">Available</span>
            <strong class="pw-stat-value"><?= number_format((int) $dashboardStats['available_slots']) ?></strong>
            <small>Ready for parking</small>
        </article>
        <article class="admin-stat-card">
            <span class="pw-stat-icon" aria-hidden="true"><i class="bi bi-car-front"></i></span>
            <span class="pw-stat-label">Occupied</span>
            <strong class="pw-stat-value"><?= number_format((int) $dashboardStats['occupied_slots']) ?></strong>
            <small>Currently marked occupied</small>
        </article>
        <article class="admin-stat-card admin-stat-card-revenue">
            <span class="pw-stat-icon" aria-hidden="true"><i class="bi bi-graph-up-arrow"></i></span>
            <span class="pw-stat-label">Today's revenue</span>
            <strong class="pw-stat-value">₱<?= number_format((float) $dashboardStats['today_revenue'], 2) ?></strong>
            <small>Paid transactions only</small>
        </article>
    </section>
    <section class="admin-location-overview" aria-labelledby="location-capacity-heading">
        <div class="section-title-row">
            <div><p class="eyebrow">Multi-location overview</p><h2 id="location-capacity-heading">Location capacity</h2></div>
            <a class="table-link" href="admin_locations.php">Manage locations</a>
        </div>
        <?php if ($locationCards === []): ?>
            <div class="empty-state"><h3>No parking locations</h3><p>Create a location to see its capacity here.</p></div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                <?php foreach ($locationCards as $locationCard): ?>
                    <?php
                    $usableSlots = (int) $locationCard['usable_slots'];
                    $occupancyPercent = $usableSlots > 0
                        ? round((int) $locationCard['occupied_slots'] / $usableSlots * 100, 1)
                        : 0.0;
                    ?>
                    <div class="col">
                        <article class="admin-stat-card admin-location-stat-card h-100">
                            <div class="admin-location-stat-heading">
                                <strong><?= h((string) $locationCard['location_name']) ?></strong>
                                <span class="location-status-badge location-status-badge--<?= strtolower((string) $locationCard['status']) ?>"><?= h((string) $locationCard['status']) ?></span>
                            </div>
                            <p class="admin-location-card-meta"><?= h((string) $locationCard['location_code']) ?> · <?= h((string) $locationCard['parking_type']) ?> · <?= h((string) $locationCard['address']) ?> · <?= h(substr((string) $locationCard['opening_time'], 0, 5)) ?>–<?= h(substr((string) $locationCard['closing_time'], 0, 5)) ?></p>
                            <p><?= number_format((int) $locationCard['available_slots']) ?> available <span aria-hidden="true">/</span> <?= number_format((int) $locationCard['usable_slots']) ?> usable · <?= number_format((int) $locationCard['total_slots']) ?> / <?= $maxSlotsPerLocation ?> slots</p>
                            <div class="location-capacity-progress" role="progressbar"
                                aria-label="Occupancy at <?= h((string) $locationCard['location_name']) ?>"
                                aria-valuenow="<?= h(number_format($occupancyPercent, 1, '.', '')) ?>" aria-valuemin="0" aria-valuemax="100">
                                <span style="width: <?= h(number_format($occupancyPercent, 1, '.', '')) ?>%"></span>
                            </div>
                            <small><?= number_format($occupancyPercent, 1) ?>% occupied <span aria-hidden="true">·</span> <?= number_format((int) $locationCard['occupied_slots']) ?> of <?= number_format($usableSlots) ?> usable</small>
                            <a class="table-link" href="admin_slots.php?location_id=<?= (int) $locationCard['location_id'] ?>">View location slots</a>
                        </article>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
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
        <a class="admin-quick-link" href="admin_locations.php"><span>01</span><strong>Parking locations</strong><small>Manage location details and capacity</small></a>
        <a class="admin-quick-link" href="admin_slots.php"><span>02</span><strong>Parking slots</strong><small>Set slot types, statuses, and floors</small></a>
        <a class="admin-quick-link" href="admin_staff.php"><span>03</span><strong>User management</strong><small>Create attendant accounts</small></a>
    </section>
</main>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
