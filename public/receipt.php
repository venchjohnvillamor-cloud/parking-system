<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_authenticated_user();
redirect_to_dashboard();

$requestedId = $_GET['id'] ?? null;
$bookingId = is_string($requestedId)
    ? filter_var($requestedId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($bookingId === false) {
    http_response_code(404);
    exit('Receipt not found.');
}

$statement = $pdo->prepare(
    "SELECT b.id, b.driver_id, b.plate_number, b.booking_type, b.checked_in_at,
        b.checked_out_at, b.amount, b.payment_method, b.payment_status,
        b.receipt_number, s.slot_code, u.name AS driver_name
    FROM bookings AS b
    INNER JOIN parking_slots AS s ON s.id = b.slot_id
    LEFT JOIN users AS u ON u.id = b.driver_id
    WHERE b.id = :id AND b.status = :completed AND b.payment_status = :paid"
);
$statement->execute([
    'id' => $bookingId,
    'completed' => 'completed',
    'paid' => 'paid',
]);
$receipt = $statement->fetch();
if (
    $receipt === false
    || ($user['role'] === 'driver' && (int) $receipt['driver_id'] !== (int) $user['id'])
    || !in_array($user['role'], ['driver', 'guard', 'admin'], true)
) {
    http_response_code(404);
    exit('Receipt not found.');
}

$pageTitle = 'Parking receipt';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section class="receipt-wrap">
        <div class="receipt-panel">
            <div class="receipt-heading">
                <span class="brand-mark" aria-hidden="true">P</span>
                <div><p class="eyebrow">Parking receipt</p><h1>Thank you</h1></div>
            </div>
            <p class="receipt-number">Receipt <?= h((string) $receipt['receipt_number']) ?></p>
            <dl class="receipt-facts">
                <div><dt>Vehicle</dt><dd><?= h((string) $receipt['plate_number']) ?></dd></div>
                <div><dt>Slot</dt><dd><?= h((string) $receipt['slot_code']) ?></dd></div>
                <div><dt>Booking type</dt><dd><?= h(ucfirst((string) $receipt['booking_type'])) ?></dd></div>
                <div><dt>Driver</dt><dd><?= h((string) ($receipt['driver_name'] ?: 'Walk-in')) ?></dd></div>
                <div><dt>Check-in</dt><dd><?= h((string) $receipt['checked_in_at']) ?></dd></div>
                <div><dt>Check-out</dt><dd><?= h((string) $receipt['checked_out_at']) ?></dd></div>
                <div><dt>Payment</dt><dd><?= h($receipt['payment_method'] === 'gcash_demo' ? 'GCash (Demo)' : 'Cash') ?></dd></div>
            </dl>
            <div class="receipt-total"><span>Total paid</span><strong>PHP <?= h(number_format((float) $receipt['amount'], 2)) ?></strong></div>
            <div class="receipt-actions">
                <button class="button button-primary" type="button" onclick="window.print()">Print receipt</button>
                <a class="button button-secondary" href="<?= h(dashboard_path((string) $user['role'])) ?>">Return to dashboard</a>
            </div>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
