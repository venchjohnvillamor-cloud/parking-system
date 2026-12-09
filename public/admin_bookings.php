<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
redirect_to_dashboard();

$statuses = ['reserved', 'occupied', 'completed', 'expired', 'cancelled'];
$types = ['reservation', 'walk_in'];
$status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], $statuses, true)
    ? $_GET['status']
    : '';
$type = is_string($_GET['type'] ?? null) && in_array($_GET['type'], $types, true)
    ? $_GET['type']
    : '';
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$fromDate = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
$toDate = is_string($_GET['to'] ?? null) ? $_GET['to'] : '';
$includeTestData = is_string($_GET['include_test_data'] ?? null)
    && $_GET['include_test_data'] === '1';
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
if (!$includeTestData) {
    $conditions[] = 'b.is_test_data = 0';
}
if ($status !== '') {
    $conditions[] = 'b.status = :status';
    $parameters['status'] = $status;
}
if ($type !== '') {
    $conditions[] = 'b.booking_type = :booking_type';
    $parameters['booking_type'] = $type;
}
if ($search !== '') {
    $conditions[] = '(b.plate_number LIKE :search_plate OR s.slot_code LIKE :search_slot OR u.name LIKE :search_name OR u.email LIKE :search_email)';
    $searchValue = '%' . $search . '%';
    $parameters['search_plate'] = $searchValue;
    $parameters['search_slot'] = $searchValue;
    $parameters['search_name'] = $searchValue;
    $parameters['search_email'] = $searchValue;
}
if ($fromDate !== '') {
    $conditions[] = 'b.booking_time >= :from_date';
    $parameters['from_date'] = $fromDate . ' 00:00:00';
}
if ($toDate !== '') {
    $conditions[] = 'b.booking_time < DATE_ADD(:to_date, INTERVAL 1 DAY)';
    $parameters['to_date'] = $toDate . ' 00:00:00';
}

$bookings = [];
if ($errors === []) {
    $whereSql = $conditions === [] ? '1 = 1' : implode(' AND ', $conditions);
    $statement = $pdo->prepare(
        "SELECT b.id, b.plate_number, b.booking_type, b.status, b.booking_time,
            b.scheduled_at, b.checked_in_at, b.checked_out_at, b.amount,
            b.payment_method, b.payment_status, b.is_test_data, b.receipt_number,
            s.slot_code, u.name AS driver_name, u.email AS driver_email
        FROM bookings AS b
        INNER JOIN parking_slots AS s ON s.id = b.slot_id
        LEFT JOIN users AS u ON u.id = b.driver_id
        WHERE {$whereSql}
        ORDER BY b.booking_time DESC, b.id DESC
        LIMIT 500"
    );
    $statement->execute($parameters);
    $bookings = $statement->fetchAll();
}

$pageTitle = 'Bookings';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Admin · Activity</p>
            <h1>Bookings</h1>
            <p>Review reservations, walk-ins, payment status, and receipts.</p>
        </div>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <form class="filter-panel" method="get" action="admin_bookings.php">
            <div class="field">
                <label for="q">Search plate, slot, driver, or email</label>
                <input id="q" name="q" type="search" value="<?= h($search) ?>">
            </div>
            <div class="field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach ($statuses as $option): ?>
                        <option value="<?= h($option) ?>" <?= $status === $option ? 'selected' : '' ?>><?= h(ucfirst($option)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="type">Booking type</label>
                <select id="type" name="type">
                    <option value="">All types</option>
                    <?php foreach ($types as $option): ?>
                        <option value="<?= h($option) ?>" <?= $type === $option ? 'selected' : '' ?>><?= h($option === 'walk_in' ? 'Walk-in' : 'Reservation') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field"><label for="from">From</label><input id="from" name="from" type="date" value="<?= h($fromDate) ?>"></div>
            <div class="field"><label for="to">To</label><input id="to" name="to" type="date" value="<?= h($toDate) ?>"></div>
            <label class="checkbox-field"><input type="checkbox" name="include_test_data" value="1" <?= $includeTestData ? 'checked' : '' ?>> Include test data</label>
            <button class="button button-primary" type="submit">Apply filters</button>
        </form>

        <?php if ($bookings === []): ?>
            <div class="empty-state"><h2>No bookings found</h2><p>Try changing the filters or include seed test data.</p></div>
        <?php else: ?>
            <p class="table-caption">Showing up to 500 most recent matching records.</p>
            <div class="table-scroll">
                <table class="data-table">
                    <thead>
                    <tr><th>Booking</th><th>Vehicle / slot</th><th>Type / driver</th><th>Status</th><th>Times</th><th>Payment</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($bookings as $booking): ?>
                        <tr>
                            <td>#<?= (int) $booking['id'] ?><?= (int) $booking['is_test_data'] === 1 ? '<br><span class="test-data-label">TEST DATA</span>' : '' ?></td>
                            <td><?= h((string) $booking['plate_number']) ?><br><span class="table-subtext"><?= h((string) $booking['slot_code']) ?></span></td>
                            <td><?= h($booking['booking_type'] === 'walk_in' ? 'Walk-in' : 'Reservation') ?><br><span class="table-subtext"><?= h((string) ($booking['driver_name'] ?: 'Walk-in')) ?></span></td>
                            <td><?= h(ucfirst((string) $booking['status'])) ?></td>
                            <td><span class="table-subtext">Booked <?= h((string) $booking['booking_time']) ?></span><br>
                                <span class="table-subtext">In <?= h((string) ($booking['checked_in_at'] ?: '—')) ?></span><br>
                                <span class="table-subtext">Out <?= h((string) ($booking['checked_out_at'] ?: '—')) ?></span></td>
                            <td><?= h(ucfirst((string) $booking['payment_status'])) ?> · PHP <?= h(number_format((float) $booking['amount'], 2)) ?><br>
                                <span class="table-subtext"><?= h((string) ($booking['payment_method'] ?: 'Not paid')) ?></span>
                                <?php if ($booking['receipt_number'] !== null): ?><br><a class="table-link" href="receipt.php?id=<?= (int) $booking['id'] ?>">Receipt</a><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
