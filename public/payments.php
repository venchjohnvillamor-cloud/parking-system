<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
$user = require_authenticated_user();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'payments.php';

$statuses = ['all', 'paid', 'unpaid'];
$status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], $statuses, true)
    ? $_GET['status']
    : 'all';
$customerCondition = $user['role'] === 'customer'
    ? ' AND v.user_id = :customer_id AND p.is_test_data = 0 AND ps.is_test_data = 0'
    : '';
$customerParameters = $user['role'] === 'customer'
    ? ['customer_id' => (int) $user['user_id']]
    : [];
$unpaidCustomerCondition = $user['role'] === 'customer'
    ? ' AND v.user_id = :customer_id'
    : '';

$paymentCondition = match ($status) {
    'paid' => " AND p.payment_status = 'Paid'",
    'unpaid' => " AND p.payment_status <> 'Paid'",
    default => '',
};
$paymentQuery = $pdo->prepare(
    "SELECT p.payment_id, p.amount, p.amount_received, p.hourly_rate,
        p.payment_method, p.payment_status, p.created_at,
        ps.session_id, ps.entry_time, ps.exit_time, ps.status AS session_status,
        v.plate_number, v.vehicle_type, u.name AS customer_name,
        s.slot_number, s.floor, l.location_name, a.name AS attendant_name
    FROM payments AS p
    INNER JOIN parking_sessions AS ps ON ps.session_id = p.session_id
    INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
    INNER JOIN users AS u ON u.user_id = v.user_id
    INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    LEFT JOIN users AS a ON a.user_id = p.attendant_id
    WHERE 1 = 1{$paymentCondition}{$customerCondition}
    ORDER BY p.created_at DESC, p.payment_id DESC"
);
$paymentQuery->execute($customerParameters);
$paymentRows = $paymentQuery->fetchAll();

$unpaidSessions = [];
if ($status !== 'paid') {
    $unpaidQuery = $pdo->prepare(
        "SELECT ps.session_id, ps.entry_time, ps.vehicle_id,
            v.plate_number, v.vehicle_type, u.name AS customer_name,
            s.slot_number, s.floor, l.location_name,
            COALESCE((
                SELECT SUM(p.amount)
                FROM payments AS p
                WHERE p.session_id = ps.session_id
                    AND p.payment_status = 'Paid'
                    AND p.is_test_data = 0
            ), 0) AS paid_amount
        FROM parking_sessions AS ps
        INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
        INNER JOIN users AS u ON u.user_id = v.user_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        WHERE ps.status = 'Active'
            AND ps.is_test_data = 0{$unpaidCustomerCondition}
        ORDER BY ps.entry_time DESC, ps.session_id DESC"
    );
    $unpaidQuery->execute($customerParameters);
    $unpaidSessions = $unpaidQuery->fetchAll();

    $now = new DateTimeImmutable('now');
    foreach ($unpaidSessions as &$session) {
        $session['fee_error'] = null;
        try {
            $session['fee_cents'] = current_session_fee_cents(
                $pdo,
                $session,
                $now->format('Y-m-d H:i:s')
            );
        } catch (DomainException $exception) {
            $session['fee_cents'] = 0;
            $session['fee_error'] = $exception->getMessage();
        }
    }
    unset($session);
}

$pageTitle = 'Payments';
$adminLayout = $user['role'] === 'admin';
$adminSection = 'payments';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<?php if ($adminLayout): ?>
<main class="admin-page-content">
<?php else: ?>
<main class="page-shell dashboard-shell payments-page">
<?php endif; ?>
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow"><?= $user['role'] === 'customer' ? 'Account · Payment history' : 'Parking operations' ?></p>
            <h1>Payments</h1>
            <p>Review completed payments and sessions awaiting attendant checkout.</p>
        </div>
        <form class="session-filter panel payment-filter" method="get" action="payments.php">
            <div class="field">
                <label for="status">Show</label>
                <select id="status" name="status">
                    <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>Payment history and unpaid sessions</option>
                    <option value="paid"<?= $status === 'paid' ? ' selected' : '' ?>>Paid payment history</option>
                    <option value="unpaid"<?= $status === 'unpaid' ? ' selected' : '' ?>>Unpaid active sessions</option>
                </select>
            </div>
            <button class="button button-secondary" type="submit">Apply filter</button>
        </form>

        <section class="payment-history-section">
            <h2>Payment history</h2>
            <?php if ($paymentRows === []): ?>
                <div class="empty-state"><h2>No payment records</h2><p>Payment transactions for this filter will appear here.</p></div>
            <?php else: ?>
                <div class="table-scroll panel session-table-panel">
                    <table class="data-table">
                        <thead>
                        <tr><th>Receipt</th><th>Session / vehicle</th><th>Location / slot</th><th>Paid</th><th>Received</th><th>Method / attendant</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($paymentRows as $payment): ?>
                            <?php
                            $hasReceipt = $payment['payment_status'] === 'Paid'
                                && $payment['session_status'] === 'Completed'
                                && $payment['exit_time'] !== null;
                            $receiptNumber = $hasReceipt
                                ? payment_receipt_number($payment)
                                : '—';
                            ?>
                            <tr>
                                <td>
                                    <?php if ($hasReceipt): ?>
                                        <a href="payment_receipt.php?payment_id=<?= (int) $payment['payment_id'] ?>"><?= h($receiptNumber) ?></a>
                                    <?php else: ?>
                                        <?= h($receiptNumber) ?>
                                    <?php endif; ?>
                                    <span class="table-subtext"><?= h((string) $payment['created_at']) ?></span>
                                </td>
                                <td>#<?= (int) $payment['session_id'] ?> · <strong><?= h((string) $payment['plate_number']) ?></strong>
                                    <span class="table-subtext"><?= h((string) $payment['customer_name']) ?> · <?= h((string) $payment['entry_time']) ?></span>
                                </td>
                                <td><?= h((string) $payment['location_name']) ?><span class="table-subtext"><?= h(($payment['floor'] !== null ? (string) $payment['floor'] . ' · ' : '') . (string) $payment['slot_number']) ?></span></td>
                                <td>PHP <?= h(number_format((float) $payment['amount'], 2)) ?></td>
                                <td>PHP <?= h(number_format((float) $payment['amount_received'], 2)) ?></td>
                                <td><?= h((string) $payment['payment_method']) ?><span class="table-subtext">Attendant: <?= h((string) ($payment['attendant_name'] ?? '—')) ?></span></td>
                                <td><span class="booking-status booking-status--<?= h(strtolower((string) $payment['payment_status'])) ?>"><?= h((string) $payment['payment_status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($status !== 'paid'): ?>
            <section class="payment-unpaid-section">
                <h2>Unpaid active sessions</h2>
                <?php if ($unpaidSessions === []): ?>
                    <div class="empty-state"><h2>No sessions awaiting checkout</h2><p>Active sessions requiring payment will appear here.</p></div>
                <?php else: ?>
                    <div class="table-scroll panel session-table-panel">
                        <table class="data-table">
                            <thead>
                            <tr><th>Session / vehicle</th><th>Location / slot</th><th>Entry time</th><th>Current fee</th><th>Paid so far</th><th>Status</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($unpaidSessions as $session): ?>
                                <tr>
                                    <td>#<?= (int) $session['session_id'] ?> · <strong><?= h((string) $session['plate_number']) ?></strong>
                                        <span class="table-subtext"><?= h((string) $session['customer_name']) ?> · <?= h((string) $session['vehicle_type']) ?></span>
                                    </td>
                                    <td><?= h((string) $session['location_name']) ?><span class="table-subtext"><?= h(($session['floor'] !== null ? (string) $session['floor'] . ' · ' : '') . (string) $session['slot_number']) ?></span></td>
                                    <td><?= h((string) $session['entry_time']) ?></td>
                                    <td>
                                        <?php if ($session['fee_error'] !== null): ?>
                                            <span class="table-subtext"><?= h((string) $session['fee_error']) ?></span>
                                        <?php else: ?>
                                            PHP <?= h(parking_format_cents((int) $session['fee_cents'])) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>PHP <?= h(number_format((float) $session['paid_amount'], 2)) ?></td>
                                    <td><span class="booking-status booking-status--active">Awaiting attendant checkout</span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($user['role'] !== 'customer'): ?>
                        <p class="payment-page-action"><a class="button button-primary" href="qr_scanner.php">Open QR scanner to record payment</a></p>
                    <?php else: ?>
                        <p class="field-hint">Payment is recorded by an attendant when your vehicle exits.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
