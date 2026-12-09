<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_authenticated_user();
redirect_to_dashboard();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'booking.php';

require_authenticated_user();

expire_reservations($pdo);

$statement = $pdo->prepare(
    'SELECT id, slot_code, zone, status FROM parking_slots WHERE is_enabled = :is_enabled ORDER BY zone, slot_code'
);
$statement->execute(['is_enabled' => 1]);
$slots = $statement->fetchAll();

$counts = [
    'available' => 0,
    'reserved' => 0,
    'occupied' => 0,
];
foreach ($slots as $slot) {
    if (isset($counts[$slot['status']])) {
        $counts[$slot['status']]++;
    }
}

$pageTitle = 'Slot map';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Live parking overview</p>
            <h1>Parking slots</h1>
            <p>See each enabled space and its current status at a glance.</p>
        </div>
        <div class="slot-summary" aria-label="Slot totals">
            <div class="slot-summary-card"><span>Available</span><strong><?= $counts['available'] ?></strong></div>
            <div class="slot-summary-card"><span>Reserved</span><strong><?= $counts['reserved'] ?></strong></div>
            <div class="slot-summary-card"><span>Occupied</span><strong><?= $counts['occupied'] ?></strong></div>
        </div>
        <?php if ($slots === []): ?>
            <div class="empty-state">
                <span class="empty-state-icon" aria-hidden="true">P</span>
                <h2>No parking slots yet</h2>
                <p>There are no enabled slots to show. An administrator can add spaces from slot management.</p>
                <?php if ((current_user()['role'] ?? '') === 'admin'): ?>
                    <a class="button button-primary" href="admin_slots.php">Manage slots</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="slot-grid">
                <?php foreach ($slots as $slot): ?>
                    <?php
                    $status = (string) $slot['status'];
                    $statusLabels = [
                        'available' => 'Available',
                        'reserved' => 'Reserved',
                        'occupied' => 'Occupied',
                    ];
                    ?>
                    <article class="slot-card slot-card--<?= h($status) ?>">
                        <div class="slot-card-top">
                            <span class="slot-code"><?= h((string) $slot['slot_code']) ?></span>
                            <span class="slot-status"><span class="status-dot" aria-hidden="true"></span><?= h($statusLabels[$status] ?? 'Unknown') ?></span>
                        </div>
                        <p><?= h((string) ($slot['zone'] ?: 'Parking area')) ?></p>
                        <?php if ($status === 'available' && (current_user()['role'] ?? '') === 'driver'): ?>
                            <a class="slot-book-link" href="book.php?slot_id=<?= (int) $slot['id'] ?>">Reserve this slot</a>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <p class="slot-legend-note">A reservation is held for 30 minutes after its scheduled arrival. Expired reservations release their slots automatically.</p>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
