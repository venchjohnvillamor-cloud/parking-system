<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
$user = require_authenticated_user();
if ($user['role'] === 'customer') {
    require_role('attendant');
}
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'parking_sessions.php';

$statuses = ['Active', 'Completed', 'Cancelled'];
$status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], $statuses, true)
    ? $_GET['status']
    : '';
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$fromDate = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
$toDate = is_string($_GET['to'] ?? null) ? $_GET['to'] : '';
$errors = [];
$validDate = static function (string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed !== false && $parsed->format('Y-m-d') === $date;
};
if ($fromDate !== '' && !$validDate($fromDate)) {
    $errors[] = 'Start date is invalid.';
}
if ($toDate !== '' && !$validDate($toDate)) {
    $errors[] = 'End date is invalid.';
}
if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    $errors[] = 'Start date must be on or before end date.';
}

$conditions = [];
$parameters = [];
if ($status !== '') {
    $conditions[] = 'ps.status = :status';
    $parameters['status'] = $status;
}
if ($fromDate !== '') {
    $conditions[] = 'ps.entry_time >= :from_date';
    $parameters['from_date'] = $fromDate . ' 00:00:00';
}
if ($toDate !== '') {
    $conditions[] = 'ps.entry_time < DATE_ADD(:to_date, INTERVAL 1 DAY)';
    $parameters['to_date'] = $toDate . ' 00:00:00';
}
if ($search !== '') {
    $conditions[] = '(v.plate_number LIKE :plate OR s.slot_number LIKE :slot OR l.location_name LIKE :location OR u.name LIKE :customer)';
    $searchValue = '%' . $search . '%';
    $parameters['plate'] = $searchValue;
    $parameters['slot'] = $searchValue;
    $parameters['location'] = $searchValue;
    $parameters['customer'] = $searchValue;
}

$sessions = [];
if ($errors === []) {
    $whereSql = $conditions === [] ? '1 = 1' : implode(' AND ', $conditions);
    $sessionsQuery = $pdo->prepare(
        "SELECT ps.session_id, ps.vehicle_id, ps.slot_id, ps.reservation_id,
            ps.entry_time, ps.exit_time, ps.total_fee, ps.status,
            v.plate_number, v.vehicle_type,
            s.slot_number, s.floor, l.location_name,
            u.name AS customer_name, a.name AS attendant_name,
            COALESCE((
                SELECT SUM(p.amount)
                FROM payments AS p
                WHERE p.session_id = ps.session_id AND p.payment_status = 'Paid'
            ), 0) AS paid_amount
        FROM parking_sessions AS ps
        INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        INNER JOIN users AS u ON u.user_id = v.user_id
        LEFT JOIN users AS a ON a.user_id = ps.attendant_id
        WHERE {$whereSql}
        ORDER BY ps.entry_time DESC, ps.session_id DESC"
    );
    $sessionsQuery->execute($parameters);
    $sessions = $sessionsQuery->fetchAll();
}

$now = new DateTimeImmutable('now');
foreach ($sessions as &$session) {
    $entry = new DateTimeImmutable((string) $session['entry_time']);
    $exit = $session['exit_time'] !== null
        ? new DateTimeImmutable((string) $session['exit_time'])
        : $now;
    $durationSeconds = max(0, $exit->getTimestamp() - $entry->getTimestamp());
    $session['duration_label'] = intdiv($durationSeconds, 3600) . 'h '
        . str_pad((string) intdiv($durationSeconds % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
    $session['display_fee'] = (string) $session['total_fee'];
    $session['fee_error'] = null;
    if ($session['status'] === 'Active') {
        try {
            $session['display_fee'] = parking_format_cents(
                current_session_fee_cents(
                    $pdo,
                    $session,
                    $now->format('Y-m-d H:i:s')
                )
            );
        } catch (DomainException $exception) {
            $session['fee_error'] = $exception->getMessage();
        }
    }
}
unset($session);

$pageTitle = 'Parking Sessions';
$adminLayout = $user['role'] === 'admin';
$adminSection = 'sessions';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<?php if ($adminLayout): ?>
<main class="admin-page-content">
<?php else: ?>
<main class="page-shell dashboard-shell">
<?php endif; ?>
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow"><?= $adminLayout ? 'Admin · Parking operations' : 'Attendant · Parking operations' ?></p>
            <h1>Parking Sessions</h1>
            <p>Review vehicle entry and exit times, current fees, payment totals, and slot assignments.</p>
        </div>
        <div class="session-page-actions">
            <a class="button button-primary" href="qr_scanner.php">Open QR scanner</a>
        </div>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <form class="session-filter panel" method="get" action="parking_sessions.php">
            <div class="field">
                <label for="q">Search plate, slot, location, or customer</label>
                <input id="q" name="q" type="search" value="<?= h($search) ?>">
            </div>
            <div class="field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach ($statuses as $option): ?>
                        <option value="<?= h($option) ?>"<?= $status === $option ? ' selected' : '' ?>><?= h($option) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field"><label for="from">Entry from</label><input id="from" name="from" type="date" value="<?= h($fromDate) ?>"></div>
            <div class="field"><label for="to">Entry to</label><input id="to" name="to" type="date" value="<?= h($toDate) ?>"></div>
            <button class="button button-secondary" type="submit">Apply filters</button>
        </form>

        <?php if ($sessions === []): ?>
            <div class="empty-state"><h2>No parking sessions found</h2><p>Change the filters or scan a vehicle to record a new entry.</p></div>
        <?php else: ?>
            <div class="table-scroll panel session-table-panel">
                <table class="data-table">
                    <thead>
                    <tr><th>Session</th><th>Vehicle / customer</th><th>Location / slot</th><th>Entry / exit</th><th>Duration</th><th>Fee / paid</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sessions as $session): ?>
                        <?php
                        $fee = (string) $session['display_fee'];
                        $feePaid = (float) $session['paid_amount'];
                        $isPaid = $feePaid >= (float) $fee;
                        ?>
                        <tr>
                            <td>#<?= (int) $session['session_id'] ?><?php if ($session['reservation_id'] !== null): ?><span class="table-subtext">Reservation #<?= (int) $session['reservation_id'] ?></span><?php endif; ?></td>
                            <td><strong><?= h((string) $session['plate_number']) ?></strong><span class="table-subtext"><?= h((string) $session['vehicle_type']) ?> · <?= h((string) $session['customer_name']) ?></span></td>
                            <td><?= h((string) $session['location_name']) ?><span class="table-subtext"><?= h(($session['floor'] !== null ? (string) $session['floor'] . ' · ' : '') . (string) $session['slot_number']) ?></span></td>
                            <td>In <?= h((string) $session['entry_time']) ?><span class="table-subtext">Out <?= h((string) ($session['exit_time'] ?? '—')) ?></span></td>
                            <td><?= h((string) $session['duration_label']) ?></td>
                            <td>
                                PHP <?= h($fee) ?>
                                <?php if ($session['fee_error'] !== null): ?><span class="table-subtext"><?= h((string) $session['fee_error']) ?></span><?php else: ?><span class="table-subtext"><?= $isPaid ? 'Paid' : 'Payment pending' ?> · PHP <?= h(number_format($feePaid, 2)) ?></span><?php endif; ?>
                            </td>
                            <td><span class="booking-status booking-status--<?= h(strtolower((string) $session['status'])) ?>"><?= h((string) $session['status']) ?></span><span class="table-subtext">Attendant: <?= h((string) ($session['attendant_name'] ?? '—')) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
