<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('customer');
redirect_to_dashboard();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'booking.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'operations.php';

expire_reservations($pdo);

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    if (post_string('action') !== 'demo_gcash') {
        $errors[] = 'Choose a valid payment method.';
    } else {
        $bookingId = filter_var(post_string('booking_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($bookingId === false) {
            $errors[] = 'Select a valid booking.';
        } else {
            $error = driver_demo_payment($pdo, (int) $bookingId, (int) current_user()['id']);
            if ($error !== null) {
                $errors[] = $error;
            } else {
                redirect('my_bookings.php?paid=' . (int) $bookingId);
            }
        }
    }
}

$statement = $pdo->prepare(
    "SELECT
        b.id, b.plate_number, b.status, b.booking_time, b.scheduled_at,
        b.expires_at, b.amount, b.payment_status, b.payment_method, b.qr_token, b.receipt_number,
        b.rate_first_period_hours, b.rate_first_period_amount, b.rate_additional_hour_amount,
        GREATEST(0, TIMESTAMPDIFF(SECOND, b.checked_in_at, CURRENT_TIMESTAMP)) AS duration_seconds,
        s.slot_code, s.zone
    FROM bookings AS b
    INNER JOIN parking_slots AS s ON s.id = b.slot_id
    WHERE b.driver_id = :driver_id
    ORDER BY b.booking_time DESC, b.id DESC"
);
$statement->execute(['driver_id' => (int) current_user()['id']]);
$bookings = $statement->fetchAll();
foreach ($bookings as &$booking) {
    $booking['current_fee'] = (string) $booking['amount'];
    if ($booking['status'] === 'occupied') {
        $rate = [
            'rate_first_period_hours' => $booking['rate_first_period_hours'],
            'rate_first_period_amount' => $booking['rate_first_period_amount'],
            'rate_additional_hour_amount' => $booking['rate_additional_hour_amount'],
        ];
        $booking['current_fee'] = format_cents(
            parking_fee_cents((int) $booking['duration_seconds'], $rate)
        );
    }
}
unset($booking);

$createdParameter = $_GET['created'] ?? null;
$createdId = is_string($createdParameter)
    ? filter_var($createdParameter, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$createdSuccessfully = false;
if ($createdId !== false) {
    foreach ($bookings as $booking) {
        if ((int) $booking['id'] === (int) $createdId) {
            $createdSuccessfully = true;
            break;
        }
    }
}
$paidParameter = $_GET['paid'] ?? null;
$paidId = is_string($paidParameter)
    ? filter_var($paidParameter, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$paidSuccessfully = false;
if ($paidId !== false) {
    foreach ($bookings as $booking) {
        if ((int) $booking['id'] === (int) $paidId && $booking['payment_status'] === 'paid') {
            $paidSuccessfully = true;
            break;
        }
    }
}

$statusLabels = [
    'reserved' => 'Reserved',
    'occupied' => 'Checked in',
    'completed' => 'Completed',
    'expired' => 'Expired',
    'cancelled' => 'Cancelled',
];

$pageTitle = 'My bookings';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Your parking activity</p>
            <h1>My bookings</h1>
            <p>Your reservation details and QR codes are kept here.</p>
        </div>
        <?php if ($createdSuccessfully): ?>
            <div class="form-success" role="status">Your slot is reserved. Keep the QR code ready for check-in.</div>
        <?php endif; ?>
        <?php if ($paidSuccessfully): ?>
            <div class="form-success" role="status">Demo GCash payment confirmed. Show your paid booking to the guard for check-out.</div>
        <?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <?php if ($bookings === []): ?>
            <div class="empty-state">
                <span class="empty-state-icon" aria-hidden="true">P</span>
                <h2>No bookings yet</h2>
                <p>When you reserve a slot, its details and QR code will appear here.</p>
                <a class="button button-primary" href="book.php">Book a slot</a>
            </div>
        <?php else: ?>
            <div class="booking-list">
                <?php foreach ($bookings as $booking): ?>
                    <?php
                    $bookingStatus = (string) $booking['status'];
                    ?>
                    <article class="booking-card">
                        <div class="booking-main">
                            <div class="booking-details">
                                <div class="booking-title-row">
                                    <h2><?= h((string) $booking['slot_code']) ?></h2>
                                    <span class="booking-status booking-status--<?= h($bookingStatus) ?>">
                                        <?= h($statusLabels[$bookingStatus] ?? 'Unknown') ?>
                                    </span>
                                </div>
                                <p class="booking-location"><?= h((string) ($booking['zone'] ?: 'Parking area')) ?></p>
                                <dl class="booking-facts">
                                    <div><dt>Plate</dt><dd><?= h((string) $booking['plate_number']) ?></dd></div>
                                    <div><dt>Arrival</dt><dd><?= h((string) $booking['scheduled_at']) ?></dd></div>
                                    <div><dt>Reservation expires</dt><dd><?= h((string) $booking['expires_at']) ?></dd></div>
                                </dl>
                                <p class="booking-payment">
                                    Payment: <strong><?= h(ucfirst((string) $booking['payment_status'])) ?></strong>
                                    <?php if ($booking['payment_method'] !== null): ?><span>Method: <?= h($booking['payment_method'] === 'gcash_demo' ? 'GCash (Demo)' : 'Cash') ?></span><?php endif; ?>
                                    <?php if ($bookingStatus === 'occupied' && $booking['payment_status'] === 'unpaid'): ?>
                                        <span>Current fee: PHP <?= h((string) $booking['current_fee']) ?>. Pay when you are ready to leave; the guard recalculates the fee at check-out.</span>
                                        <form method="post" action="my_bookings.php">
                                            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="demo_gcash">
                                            <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                                            <button class="button button-primary button-small" type="submit">Pay with GCash (Demo)</button>
                                        </form>
                                    <?php elseif ($bookingStatus === 'occupied' && $booking['payment_status'] === 'paid'): ?>
                                        <span>Paid PHP <?= h((string) $booking['amount']) ?>. Ask the guard to complete check-out.</span>
                                    <?php endif; ?>
                                    <?php if ($bookingStatus === 'completed' && $booking['receipt_number'] !== null): ?>
                                        <a class="table-link" href="receipt.php?id=<?= (int) $booking['id'] ?>">View receipt</a>
                                    <?php endif; ?>
                                </p>
                            </div>
                            <div class="booking-qr">
                                <img src="<?= h(booking_qr_data_uri((string) $booking['qr_token'])) ?>" alt="QR code for booking <?= (int) $booking['id'] ?>">
                                <span>Reservation QR</span>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
