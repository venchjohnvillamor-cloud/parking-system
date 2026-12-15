<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('customer');
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'payments.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'customer_portal.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'reservations.php';
header('Cache-Control: no-store, private');

$user = current_user();
$customerId = (int) $user['user_id'];
$settings = load_parkwise_system_settings($pdo);
expire_parkwise_reservations($pdo, $settings['reservation_grace_minutes']);
$availability = customer_availability_snapshot($pdo);

$vehiclesQuery = $pdo->prepare(
    'SELECT vehicle_id, plate_number, vehicle_type, model, color
    FROM vehicles
    WHERE user_id = :user_id
    ORDER BY plate_number, vehicle_id'
);
$vehiclesQuery->execute(['user_id' => $customerId]);
$vehicles = $vehiclesQuery->fetchAll();

$reservationsQuery = $pdo->prepare(
    "SELECT r.reservation_id, r.start_time, r.end_time, r.status,
        s.slot_number, s.floor, l.location_name, v.plate_number, v.vehicle_type
    FROM reservations AS r
    INNER JOIN parking_slots AS s ON s.slot_id = r.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    INNER JOIN vehicles AS v ON v.vehicle_id = r.vehicle_id
    WHERE r.user_id = :user_id
        AND r.status IN ('Pending', 'Confirmed')
    ORDER BY r.start_time, r.reservation_id"
);
$reservationsQuery->execute(['user_id' => $customerId]);
$reservations = $reservationsQuery->fetchAll();

$activeSessionQuery = $pdo->prepare(
    "SELECT ps.session_id, ps.entry_time, ps.vehicle_id, ps.slot_id,
        v.plate_number, v.vehicle_type,
        s.slot_number, s.floor, l.location_name, l.address
    FROM parking_sessions AS ps
    INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
    INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    WHERE v.user_id = :user_id
        AND ps.status = 'Active'
        AND ps.exit_time IS NULL
    ORDER BY ps.entry_time DESC, ps.session_id DESC
    "
);
$activeSessionQuery->execute(['user_id' => $customerId]);
$activeSessions = $activeSessionQuery->fetchAll();
foreach ($activeSessions as &$activeSession) {
    $activeSession['estimated_fee_cents'] = null;
    $activeSession['hourly_rate_cents'] = null;
    $activeSession['fee_error'] = null;
    try {
        $activeSession['estimated_fee_cents'] = current_session_fee_cents(
            $pdo,
            $activeSession,
            (new DateTimeImmutable('now'))->format('Y-m-d H:i:s')
        );
        $rateQuery = $pdo->prepare(
            'SELECT hourly_rate
            FROM parking_rates
            WHERE vehicle_type = :vehicle_type AND is_active = TRUE
            LIMIT 1'
        );
        $rateQuery->execute(['vehicle_type' => (string) $activeSession['vehicle_type']]);
        $hourlyRate = $rateQuery->fetchColumn();
        if ($hourlyRate === false) {
            throw new DomainException('No active hourly rate is configured for this vehicle type.');
        }
        $activeSession['hourly_rate_cents'] = parking_rate_to_cents((string) $hourlyRate);
    } catch (DomainException | InvalidArgumentException $exception) {
        $activeSession['fee_error'] = $exception->getMessage();
    }
}
unset($activeSession);

$historyQuery = $pdo->prepare(
    "SELECT ps.session_id, ps.entry_time, ps.exit_time, ps.total_fee,
        v.plate_number, v.vehicle_type, s.slot_number, s.floor, l.location_name,
        (
            SELECT p.payment_id
            FROM payments AS p
            WHERE p.session_id = ps.session_id
                AND p.payment_status = 'Paid'
                AND p.is_test_data = FALSE
            ORDER BY p.payment_id DESC
            LIMIT 1
        ) AS payment_id
    FROM parking_sessions AS ps
    INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
    INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    WHERE v.user_id = :user_id AND ps.status = 'Completed' AND ps.is_test_data = FALSE
    ORDER BY ps.exit_time DESC, ps.session_id DESC
    LIMIT 8"
);
$historyQuery->execute(['user_id' => $customerId]);
$parkingHistory = $historyQuery->fetchAll();

$paymentsQuery = $pdo->prepare(
    "SELECT p.payment_id, p.amount, p.payment_method, p.payment_status, p.created_at,
        ps.session_id, ps.status AS session_status, ps.exit_time,
        v.plate_number, s.floor, l.location_name
    FROM payments AS p
    INNER JOIN parking_sessions AS ps ON ps.session_id = p.session_id
    INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
    INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    WHERE v.user_id = :user_id AND p.is_test_data = FALSE AND ps.is_test_data = FALSE
    ORDER BY p.created_at DESC, p.payment_id DESC
    LIMIT 5"
);
$paymentsQuery->execute(['user_id' => $customerId]);
$paymentHistory = $paymentsQuery->fetchAll();

$availableCount = array_sum(array_column($availability, 'available_count'));
$upcomingReservationCount = count($reservations);
$pageTitle = 'Customer dashboard';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell customer-dashboard">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Customer dashboard</p>
            <h1>Welcome, <?= h((string) $user['name']) ?>.</h1>
            <p>Your parking, vehicles, reservations and payment records in one place.</p>
        </div>

        <section class="customer-availability-section" aria-labelledby="availability-heading"
            data-customer-availability data-endpoint="customer_availability.php">
            <div class="section-title-row">
                <div><p class="eyebrow">Live parking</p><h2 id="availability-heading">Available slots</h2></div>
                <span data-availability-total><?= (int) $availableCount ?> available</span>
            </div>
            <p class="customer-refresh-note" data-availability-message role="status">
                Availability refreshes automatically every 30 seconds.
            </p>
            <div class="customer-location-grid" data-availability-locations>
                <?php if ($availability === []): ?>
                    <div class="empty-state"><h2>No active parking locations</h2><p>Parking availability will appear when an administrator activates a location.</p></div>
                <?php else: ?>
                    <?php foreach ($availability as $location): ?>
                        <article class="panel customer-location-card" data-availability-location="<?= (int) $location['location_id'] ?>">
                            <div class="customer-location-heading">
                                <div><p class="eyebrow"><?= h((string) $location['location_code']) ?> · <?= h((string) $location['address']) ?></p><h3><?= h((string) $location['location_name']) ?></h3></div>
                                <span class="customer-location-status"><?= h((string) $location['status']) ?></span>
                                <span class="customer-availability-count" data-availability-count>
                                    <?= (int) $location['available_count'] ?> available of <?= (int) $location['total_count'] ?>
                                </span>
                            </div>
                            <p class="customer-location-meta" data-location-meta>
                                <?= h((string) $location['parking_type']) ?>
                                · <?= h(substr((string) $location['opening_time'], 0, 5)) ?>
                                – <?= h(substr((string) $location['closing_time'], 0, 5)) ?>
                                · <?= (int) $location['capacity_count'] ?> / <?= (int) $location['max_slots'] ?> slots
                            </p>
                            <a class="table-link" href="reservations.php?location_id=<?= (int) $location['location_id'] ?>">Reserve a slot <span aria-hidden="true">→</span></a>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <p class="customer-refresh-timestamp" data-availability-updated></p>
        </section>

        <section class="customer-portal-section" aria-labelledby="vehicles-heading">
            <div class="section-title-row">
                <div><p class="eyebrow">Vehicles and QR codes</p><h2 id="vehicles-heading">Your vehicles</h2></div>
                <span><?= count($vehicles) ?></span>
            </div>
            <?php if ($vehicles === []): ?>
                <div class="empty-state"><h2>No vehicles registered</h2><p>Add a vehicle to reserve spaces and get its permanent parking QR.</p><a class="button button-primary" href="vehicles.php">Add a vehicle</a></div>
            <?php else: ?>
                <div class="customer-vehicle-grid">
                    <?php foreach ($vehicles as $vehicle): ?>
                        <article class="panel customer-vehicle-card">
                            <p class="eyebrow"><?= h((string) $vehicle['vehicle_type']) ?></p>
                            <h3><?= h((string) $vehicle['plate_number']) ?></h3>
                            <p><?= h((string) ($vehicle['model'] ?: 'Vehicle')) ?><?= $vehicle['color'] !== null && $vehicle['color'] !== '' ? ' · ' . h((string) $vehicle['color']) : '' ?></p>
                            <div class="customer-card-actions">
                                <a class="button button-primary button-small" href="vehicle_qr.php?vehicle_id=<?= (int) $vehicle['vehicle_id'] ?>">Show QR</a>
                                <a class="button button-secondary button-small" href="vehicles.php">Manage vehicle</a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="customer-portal-section" aria-labelledby="reservation-heading">
            <div class="section-title-row">
                <div><p class="eyebrow">Upcoming arrivals</p><h2 id="reservation-heading">Upcoming arrivals</h2></div>
                <span><?= (int) $upcomingReservationCount ?></span>
            </div>
            <?php if ($reservations === []): ?>
                <div class="empty-state"><h2>No active reservations</h2><p>When you reserve a slot, its arrival details and QR access link will appear here.</p><a class="button button-primary" href="reservations.php">Reserve a slot</a></div>
            <?php else: ?>
                <div class="customer-record-list">
                    <?php foreach ($reservations as $reservation): ?>
                        <?php $reservationStart = new DateTimeImmutable((string) $reservation['start_time']); ?>
                        <article class="panel customer-record-card">
                            <div>
                                <p class="eyebrow"><?= h((string) $reservation['location_name']) ?> · <?= $reservation['floor'] !== null ? h((string) $reservation['floor']) . ' · ' : '' ?><?= h((string) $reservation['slot_number']) ?></p>
                                <h3><?= h((string) $reservation['plate_number']) ?></h3>
                                <p><?= h($reservationStart->format('M j, Y · g:i A')) ?> · <?= h((string) $reservation['vehicle_type']) ?></p>
                                <p><?= h(reservation_arrival_window_message(
                                    $reservationStart,
                                    $settings['reservation_early_arrival_minutes'],
                                    $settings['reservation_grace_minutes']
                                )) ?></p>
                            </div>
                            <span class="booking-status booking-status--<?= h(strtolower(str_replace(' ', '-', (string) $reservation['status']))) ?>"><?= h((string) $reservation['status']) ?></span>
                            <a class="button button-secondary button-small" href="reservations.php#my-reservations">Manage reservation QR</a>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="customer-portal-section" aria-labelledby="current-session-heading">
            <div class="section-title-row">
                <div><p class="eyebrow">On-site parking</p><h2 id="current-session-heading">Current parking sessions</h2></div>
                <span><?= count($activeSessions) ?> active</span>
            </div>
            <?php if ($activeSessions === []): ?>
                <div class="empty-state"><h2>No active parking sessions</h2><p>When an attendant checks in your vehicles, their timers and estimated fees will appear here.</p></div>
            <?php else: ?>
                <div class="customer-record-list">
                    <?php foreach ($activeSessions as $activeSession): ?>
                        <?php
                        $entryDate = new DateTimeImmutable((string) $activeSession['entry_time']);
                        $feeAttributes = ' data-session-timer data-entry-time="' . (int) ($entryDate->getTimestamp() * 1000) . '"';
                        if ($activeSession['hourly_rate_cents'] !== null) {
                            $feeAttributes .= ' data-hourly-rate-cents="' . (int) $activeSession['hourly_rate_cents'] . '"';
                        }
                        ?>
                        <article class="panel customer-current-session"<?= $feeAttributes ?>>
                            <div class="customer-current-session-heading">
                                <div><p class="eyebrow"><?= h((string) $activeSession['location_name']) ?> · <?= $activeSession['floor'] !== null ? h((string) $activeSession['floor']) . ' · ' : '' ?><?= h((string) $activeSession['slot_number']) ?></p><h3><?= h((string) $activeSession['plate_number']) ?></h3></div>
                                <span class="booking-status booking-status--active">Parked</span>
                            </div>
                            <dl class="booking-facts">
                                <div><dt>Entry time</dt><dd><?= h($entryDate->format('M j, Y · g:i:s A')) ?></dd></div>
                                <div><dt>Parking duration</dt><dd data-session-duration>Calculating…</dd></div>
                                <div><dt>Estimated fee</dt><dd data-session-fee>
                                    <?php if ($activeSession['fee_error'] !== null): ?>
                                        <?= h((string) $activeSession['fee_error']) ?>
                                    <?php else: ?>
                                        PHP <?= h(parking_format_cents((int) $activeSession['estimated_fee_cents'])) ?>
                                    <?php endif; ?>
                                </dd></div>
                            </dl>
                            <p class="customer-session-note">Fee is estimated at the active hourly rate and rounded up by the hour. The final amount is confirmed at checkout.</p>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="customer-portal-section" aria-labelledby="parking-history-heading">
            <div class="section-title-row">
                <div><p class="eyebrow">Past visits</p><h2 id="parking-history-heading">Parking history</h2></div>
                <span>Latest <?= count($parkingHistory) ?> visits</span>
            </div>
            <?php if ($parkingHistory === []): ?>
                <div class="empty-state"><h2>No completed parking visits</h2><p>Your parking history will appear when a session has been checked out.</p></div>
            <?php else: ?>
                <div class="customer-record-list">
                    <?php foreach ($parkingHistory as $history): ?>
                        <?php
                        $historyEntry = new DateTimeImmutable((string) $history['entry_time']);
                        $historyExit = new DateTimeImmutable((string) $history['exit_time']);
                        $durationSeconds = max(0, $historyExit->getTimestamp() - $historyEntry->getTimestamp());
                        ?>
                        <article class="panel customer-record-card">
                            <div>
                                <p class="eyebrow"><?= h((string) $history['location_name']) ?> · <?= $history['floor'] !== null ? h((string) $history['floor']) . ' · ' : '' ?><?= h((string) $history['slot_number']) ?></p>
                                <h3><?= h((string) $history['plate_number']) ?></h3>
                                <p><?= h($historyEntry->format('M j, Y · g:i A')) ?> – <?= h($historyExit->format('g:i A')) ?>
                                    · <?= intdiv($durationSeconds, 3600) ?>h <?= str_pad((string) intdiv($durationSeconds % 3600, 60), 2, '0', STR_PAD_LEFT) ?>m</p>
                            </div>
                            <strong>PHP <?= h(number_format((float) $history['total_fee'], 2)) ?></strong>
                            <?php if ($history['payment_id'] !== null): ?>
                                <a class="button button-secondary button-small" href="payment_receipt.php?payment_id=<?= (int) $history['payment_id'] ?>">Receipt</a>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="customer-portal-section" aria-labelledby="payment-history-heading">
            <div class="section-title-row">
                <div><p class="eyebrow">Transactions</p><h2 id="payment-history-heading">Payment history</h2></div>
                <a class="table-link" href="payments.php">All payments</a>
            </div>
            <?php if ($paymentHistory === []): ?>
                <div class="empty-state"><h2>No payments yet</h2><p>Payment details and downloadable receipts will appear here after checkout.</p></div>
            <?php else: ?>
                <div class="customer-record-list">
                    <?php foreach ($paymentHistory as $payment): ?>
                        <?php
                        $hasReceipt = $payment['payment_status'] === 'Paid'
                            && $payment['session_status'] === 'Completed'
                            && $payment['exit_time'] !== null;
                        ?>
                        <article class="panel customer-record-card">
                            <div>
                                <p class="eyebrow"><?= h((string) $payment['location_name']) ?><?= $payment['floor'] !== null ? ' · ' . h((string) $payment['floor']) : '' ?> · Session #<?= (int) $payment['session_id'] ?></p>
                                <h3><?= h((string) $payment['plate_number']) ?></h3>
                                <p><?= h((string) $payment['created_at']) ?> · <?= h((string) $payment['payment_method']) ?></p>
                            </div>
                            <strong>PHP <?= h(number_format((float) $payment['amount'], 2)) ?></strong>
                            <span class="booking-status booking-status--<?= h(strtolower((string) $payment['payment_status'])) ?>"><?= h((string) $payment['payment_status']) ?></span>
                            <?php if ($hasReceipt): ?>
                                <a class="button button-secondary button-small" href="payment_receipt.php?payment_id=<?= (int) $payment['payment_id'] ?>">Download receipt</a>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <div class="customer-dashboard-actions">
            <a class="button button-secondary" href="profile.php">Manage profile</a>
            <a class="button button-primary" href="reservations.php">Reserve a slot</a>
        </div>
    </section>
</main>
<script src="assets/js/customer-portal.js" defer></script>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
