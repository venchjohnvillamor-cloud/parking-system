<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
$user = require_authenticated_user();
if ($user['role'] === 'customer') {
    require_role('admin');
}
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'reservations.php';

$settings = load_parkwise_system_settings($pdo);
expire_parkwise_reservations($pdo, $settings['reservation_grace_minutes']);
$errors = [];
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('Only administrators can cancel reservations.');
    }

    $reservationId = filter_var(post_string('reservation_id'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    try {
        if (post_string('action') !== 'admin_cancel' || $reservationId === false) {
            throw new DomainException('Choose a valid reservation to cancel.');
        }
        cancel_parkwise_reservation_as_admin(
            $pdo,
            (int) $user['user_id'],
            (int) $reservationId,
            post_string('cancellation_reason')
        );
        redirect('admin_reservations.php?cancelled=1');
    } catch (DomainException | InvalidArgumentException $exception) {
        $errors[] = $exception->getMessage();
    }
}

$validStatuses = ['Pending', 'Confirmed', 'Checked-in', 'Completed', 'Cancelled', 'Expired'];
$status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], $validStatuses, true)
    ? $_GET['status']
    : '';
$conditions = [];
$parameters = [];
if ($status !== '') {
    $conditions[] = 'r.status = :status';
    $parameters['status'] = $status;
}
$whereSql = $conditions === [] ? '1 = 1' : implode(' AND ', $conditions);
$reservationsQuery = $pdo->prepare(
    "SELECT r.reservation_id, r.start_time, r.end_time, r.status, r.cancellation_reason, r.created_at,
        u.name AS customer_name, u.email AS customer_email,
        v.plate_number, v.vehicle_type,
        s.slot_number, s.floor, l.location_name
    FROM reservations AS r
    INNER JOIN users AS u ON u.user_id = r.user_id
    INNER JOIN vehicles AS v ON v.vehicle_id = r.vehicle_id
    INNER JOIN parking_slots AS s ON s.slot_id = r.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    WHERE {$whereSql}
    ORDER BY r.start_time DESC, r.reservation_id DESC"
);
$reservationsQuery->execute($parameters);
$reservations = $reservationsQuery->fetchAll();
$notice = is_string($_GET['cancelled'] ?? null) && $_GET['cancelled'] === '1'
    ? 'Reservation cancelled and the reason recorded.'
    : '';

$pageTitle = 'Reservations';
$adminLayout = $user['role'] === 'admin';
$adminSection = 'reservations';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<?php if ($adminLayout): ?>
<main class="admin-page-content">
<?php else: ?>
<main class="page-shell dashboard-shell">
<?php endif; ?>
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow"><?= $adminLayout ? 'Admin · Parking operations' : 'Attendant · Parking operations' ?></p>
            <h1>Reservations</h1>
            <p>Review customer vehicles, reserved slots, arrival windows, and reservation statuses.</p>
        </div>
        <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <form class="reservation-admin-filter panel" method="get" action="admin_reservations.php">
            <div class="field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach ($validStatuses as $option): ?>
                        <option value="<?= h($option) ?>"<?= $status === $option ? ' selected' : '' ?>><?= h($option) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="button button-secondary" type="submit">Filter</button>
        </form>

        <?php if ($reservations === []): ?>
            <div class="empty-state"><h2>No reservations found</h2><p>Customer reservations will appear here after they book a slot.</p></div>
        <?php else: ?>
            <p class="table-caption">All matching reservations.</p>
            <div class="table-scroll panel admin-reservation-panel">
                <table class="data-table">
                    <thead>
                    <tr><th>Reservation</th><th>Customer</th><th>Vehicle</th><th>Location / slot</th><th>Arrival window</th><th>Status</th><?php if ($user['role'] === 'admin'): ?><th>Actions</th><?php endif; ?></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($reservations as $reservation): ?>
                        <?php $reservationStart = new DateTimeImmutable((string) $reservation['start_time']); ?>
                        <tr>
                            <td>#<?= (int) $reservation['reservation_id'] ?><span class="table-subtext">Created <?= h((string) $reservation['created_at']) ?></span></td>
                            <td><strong><?= h((string) $reservation['customer_name']) ?></strong><span class="table-subtext"><?= h((string) $reservation['customer_email']) ?></span></td>
                            <td><?= h((string) $reservation['plate_number']) ?><span class="table-subtext"><?= h((string) $reservation['vehicle_type']) ?></span></td>
                            <td><?= h((string) $reservation['location_name']) ?><span class="table-subtext"><?= h(($reservation['floor'] !== null ? (string) $reservation['floor'] . ' · ' : '') . (string) $reservation['slot_number']) ?></span></td>
                            <td><?= h($reservationStart->format('M j, Y · g:i A')) ?><span class="table-subtext"><?= h(reservation_arrival_window_message(
                                $reservationStart,
                                $settings['reservation_early_arrival_minutes'],
                                $settings['reservation_grace_minutes']
                            )) ?></span></td>
                            <td>
                                <span class="booking-status booking-status--<?= h(strtolower((string) $reservation['status'])) ?>"><?= h((string) $reservation['status']) ?></span>
                                <?php if (is_string($reservation['cancellation_reason']) && $reservation['cancellation_reason'] !== ''): ?>
                                    <span class="table-subtext">Reason: <?= h((string) $reservation['cancellation_reason']) ?></span>
                                <?php endif; ?>
                            </td>
                            <?php if ($user['role'] === 'admin'): ?>
                                <td>
                                    <?php if (in_array($reservation['status'], ['Pending', 'Confirmed'], true)): ?>
                                        <form method="post" action="admin_reservations.php" class="reservation-admin-cancel-form">
                                            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="admin_cancel">
                                            <input type="hidden" name="reservation_id" value="<?= (int) $reservation['reservation_id'] ?>">
                                            <label class="visually-hidden" for="cancellation_reason_<?= (int) $reservation['reservation_id'] ?>">Reason for cancelling reservation #<?= (int) $reservation['reservation_id'] ?></label>
                                            <input id="cancellation_reason_<?= (int) $reservation['reservation_id'] ?>" name="cancellation_reason" type="text" maxlength="500" placeholder="Reason" required>
                                            <button class="admin-danger-button button-small" type="submit">Cancel</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
