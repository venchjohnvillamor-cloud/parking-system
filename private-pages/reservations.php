<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('customer');
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'reservations.php';
header('Cache-Control: no-store, private');

$settings = load_parkwise_system_settings($pdo);
expire_parkwise_reservations($pdo, $settings['reservation_grace_minutes']);

$customerId = (int) current_user()['user_id'];
$locationsQuery = $pdo->prepare(
    "SELECT location_id, location_name, location_code, address, parking_type,
        opening_time, closing_time, status,
        (SELECT COUNT(*) FROM parking_slots AS capacity_slots
         WHERE capacity_slots.location_id = parking_locations.location_id) AS slot_count
    FROM parking_locations
    WHERE status = 'Active'
    ORDER BY location_name, location_id"
);
$locationsQuery->execute();
$locations = $locationsQuery->fetchAll();
$locationIds = array_map(static fn(array $location): int => (int) $location['location_id'], $locations);

$errors = [];
$notice = '';
$action = '';
$selectedSlotId = '';
$selectedVehicleId = '';
$startInput = '';
$locationId = null;
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$requestedStartValid = true;
$defaultStart = $now->setTime(
    (int) $now->format('H'),
    (int) $now->format('i')
)->modify('+15 minutes');
$startTime = $defaultStart;

$requestedLocation = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? post_string('location_id')
    : (is_string($_GET['location_id'] ?? null) ? $_GET['location_id'] : '');
$parsedLocation = filter_var($requestedLocation, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($requestedLocation === '') {
    $locationId = $locationIds[0] ?? null;
} elseif ($parsedLocation !== false && in_array((int) $parsedLocation, $locationIds, true)) {
    $locationId = (int) $parsedLocation;
} else {
    $locationId = null;
}
$locationsById = [];
foreach ($locations as $option) {
    $locationsById[(int) $option['location_id']] = $option;
}
$location = $locationId !== null ? ($locationsById[$locationId] ?? null) : null;

$requestedStart = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? post_string('start_time')
    : (is_string($_GET['start_time'] ?? null) ? $_GET['start_time'] : '');
if ($requestedStart !== '') {
    $parsedStart = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i',
        $requestedStart,
        new DateTimeZone('Asia/Manila')
    );
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (
        $parsedStart === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $parsedStart->format('Y-m-d\TH:i') !== $requestedStart
    ) {
        $requestedStartValid = false;
        $errors[] = 'Choose a valid reservation date and time.';
    } else {
        $startTime = $parsedStart;
        $startInput = $requestedStart;
    }
}
if (
    $_SERVER['REQUEST_METHOD'] !== 'POST'
    && $requestedStart !== ''
    && $startTime <= new DateTimeImmutable('now')
) {
    $errors[] = 'Choose a future arrival date and time to check availability.';
}
if ($startInput === '') {
    $startInput = $startTime->format('Y-m-d\TH:i');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $action = post_string('action');
    $selectedSlotId = post_string('slot_id');
    $selectedVehicleId = post_string('vehicle_id');
    $reservationId = filter_var(post_string('reservation_id'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);

    try {
        if ($action === 'create') {
            if ($locationId === null) {
                throw new DomainException('That parking location is inactive or unavailable.');
            }
            $slotId = filter_var($selectedSlotId, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            $vehicleId = filter_var($selectedVehicleId, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if ($slotId === false) {
                throw new DomainException('Choose an available slot from the slot grid.');
            }
            if ($vehicleId === false) {
                throw new DomainException('Choose a vehicle registered to your account.');
            }
            if (!$requestedStartValid || $requestedStart === '' || $startTime <= new DateTimeImmutable('now')) {
                throw new DomainException('Reservation date and time must be in the future.');
            }
            if (
                $settings['reservation_window_days'] > 0
                && $startTime > (new DateTimeImmutable('now'))->modify(
                    '+' . $settings['reservation_window_days'] . ' days'
                )
            ) {
                throw new DomainException(
                    'Choose a reservation time within the ' . $settings['reservation_window_days'] . '-day booking window.'
                );
            }

            $created = create_parkwise_reservation(
                $pdo,
                $customerId,
                (int) $vehicleId,
                (int) $slotId,
                $startTime,
                $settings['reservation_grace_minutes'],
                $settings['reservation_early_arrival_minutes'],
                $locationId
            );
            $_SESSION['reservation_qr_flash'] = [
                'reservation_id' => $created['reservation_id'],
                'token' => $created['qr_token'],
            ];
            redirect('reservations.php?created=' . $created['reservation_id']);
        }

        if ($action === 'cancel') {
            if ($reservationId === false) {
                throw new DomainException('Choose a valid reservation to cancel.');
            }
            cancel_parkwise_reservation(
                $pdo,
                $customerId,
                (int) $reservationId,
                $settings['cancellation_cutoff_minutes']
            );
            $_SESSION['reservation_notice_flash'] = 'Reservation cancelled.';
            redirect('reservations.php#my-reservations');
        }

        if ($action === 'show_qr') {
            if ($reservationId === false) {
                throw new DomainException('Choose a valid reservation QR code.');
            }
            $token = issue_parkwise_reservation_qr($pdo, $customerId, (int) $reservationId);
            $_SESSION['reservation_qr_flash'] = [
                'reservation_id' => (int) $reservationId,
                'token' => $token,
            ];
            redirect('reservations.php?qr=' . (int) $reservationId);
        }

        if ($action === 'regenerate_qr') {
            if ($reservationId === false) {
                throw new DomainException('Choose a valid reservation QR code.');
            }
            $token = regenerate_parkwise_reservation_qr($pdo, $customerId, (int) $reservationId);
            $_SESSION['reservation_qr_flash'] = [
                'reservation_id' => (int) $reservationId,
                'token' => $token,
            ];
            redirect('reservations.php?qr=' . (int) $reservationId . '&regenerated=1');
        }

        throw new DomainException('Choose a valid reservation action.');
    } catch (DomainException | InvalidArgumentException $exception) {
        $errors[] = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($action === 'cancel') {
            error_log('ParkEase reservation cancellation failed: ' . $exception->getMessage());
            $errors[] = 'Cancellation could not be completed. Refresh and try again. If it persists, contact parking staff.';
        } elseif ($exception->getCode() === '23000') {
            $errors[] = 'The slot or vehicle changed while booking. Refresh the availability and try again.';
        } else {
            throw $exception;
        }
    }
}

$slots = [];
$availableSlotIds = [];
$overlappingSlotIds = [];
if ($location !== null && $startTime > new DateTimeImmutable('now')) {
    $arrivalWindow = reservation_arrival_window(
        $startTime,
        $settings['reservation_early_arrival_minutes'],
        $settings['reservation_grace_minutes']
    );
    $withinOperatingHours = reservation_fits_location_hours(
        $arrivalWindow['opens_at'],
        $arrivalWindow['closes_at'],
        (string) $location['opening_time'],
        (string) $location['closing_time']
    );
    if (!$withinOperatingHours && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $errors[] = 'Choose an arrival time whose reservation window falls within the location operating hours.';
    }
    $slotsQuery = $pdo->prepare(
        "SELECT s.slot_id, s.slot_number, s.slot_type, s.status,
            s.floor,
            EXISTS (
                SELECT 1
                FROM parking_sessions AS ps
                WHERE ps.slot_id = s.slot_id
                    AND ps.status = 'Active'
                    AND ps.exit_time IS NULL
            ) AS has_active_session
        FROM parking_slots AS s
        WHERE s.location_id = :location_id
        ORDER BY s.slot_number, s.slot_id"
    );
    $slotsQuery->execute(['location_id' => $locationId]);
    $slots = $slotsQuery->fetchAll();

    $overlapQuery = $pdo->prepare(
        "SELECT DISTINCT r.slot_id
        FROM reservations AS r
        WHERE (
            r.status IN ('Pending', 'Confirmed')
            OR (
                r.status = 'Checked-in'
                AND EXISTS (
                    SELECT 1
                    FROM parking_sessions AS ps
                    WHERE ps.reservation_id = r.reservation_id
                        AND ps.status = 'Active'
                        AND ps.exit_time IS NULL
                )
            )
        )
            AND r.start_time - (:early_interval * INTERVAL '1 minute') <= :candidate_end
            AND r.start_time + (:grace_interval * INTERVAL '1 minute') >= :candidate_start"
    );
    $overlapQuery->execute([
        'candidate_end' => $arrivalWindow['closes_at']->format('Y-m-d H:i:s'),
        'candidate_start' => $arrivalWindow['opens_at']->format('Y-m-d H:i:s'),
        'early_interval' => (int) $settings['reservation_early_arrival_minutes'],
        'grace_interval' => (int) $settings['reservation_grace_minutes'],
    ]);
    $overlappingSlotIds = array_map('intval', $overlapQuery->fetchAll(PDO::FETCH_COLUMN));

    if ($withinOperatingHours) {
        foreach ($slots as $slot) {
            $slotId = (int) $slot['slot_id'];
            if (
                $slot['status'] === 'Available'
                && (int) $slot['has_active_session'] === 0
                && !in_array($slotId, $overlappingSlotIds, true)
            ) {
                $availableSlotIds[] = $slotId;
            }
        }
    }
}

$vehiclesQuery = $pdo->prepare(
    'SELECT vehicle_id, plate_number, vehicle_type
    FROM vehicles
    WHERE user_id = :user_id
    ORDER BY plate_number, vehicle_id'
);
$vehiclesQuery->execute(['user_id' => $customerId]);
$vehicles = $vehiclesQuery->fetchAll();

$reservationsQuery = $pdo->prepare(
    'SELECT r.reservation_id, r.start_time, r.end_time, r.status, r.cancellation_reason,
        s.slot_number, s.floor, l.location_name, v.plate_number, v.vehicle_type
    FROM reservations AS r
    INNER JOIN parking_slots AS s ON s.slot_id = r.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    INNER JOIN vehicles AS v ON v.vehicle_id = r.vehicle_id
    WHERE r.user_id = :user_id AND r.status <> \'Cancelled\'
    ORDER BY r.start_time DESC, r.reservation_id DESC'
);
$reservationsQuery->execute(['user_id' => $customerId]);
$reservations = $reservationsQuery->fetchAll();

$qrFlash = $_SESSION['reservation_qr_flash'] ?? null;
unset($_SESSION['reservation_qr_flash']);
$qrDataUri = null;
$qrTokenValue = null;
$qrReservationId = null;
if (
    is_array($qrFlash)
    && isset($qrFlash['reservation_id'], $qrFlash['token'])
    && is_int($qrFlash['reservation_id'])
    && is_string($qrFlash['token'])
) {
    $qrReservationId = $qrFlash['reservation_id'];
    $qrTokenValue = $qrFlash['token'];
    $qrDataUri = qr_code_data_uri($qrTokenValue);
}

if (is_string($_GET['created'] ?? null)) {
    $notice = 'Reservation confirmed. Keep the reservation QR code ready for arrival.';
} elseif (is_string($_GET['cancelled'] ?? null)) {
    $notice = 'Reservation cancelled.';
} elseif (is_string($_GET['regenerated'] ?? null)) {
    $notice = 'Reservation QR regenerated. The previous code is no longer valid.';
} elseif (is_string($_GET['qr'] ?? null)) {
    $notice = 'Your current reservation QR code is shown below.';
}
$reservationNoticeFlash = $_SESSION['reservation_notice_flash'] ?? null;
unset($_SESSION['reservation_notice_flash']);
if (is_string($reservationNoticeFlash)) {
    $notice = $reservationNoticeFlash;
}

$pageTitle = 'Reservations';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell reservations-page">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Customer parking</p>
            <h1>Reserve a parking slot</h1>
            <p>Select your arrival time to see which spaces are free for that reservation window.</p>
        </div>
        <?php if ($notice !== ''): ?><div class="pw-toast pw-toast--success reservation-toast" role="status" aria-live="polite"><i class="bi bi-check-circle" aria-hidden="true"></i><?= h($notice) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>

        <section class="reserve-location-picker" aria-labelledby="reserve-location-heading">
            <div class="section-title-row">
                <div><p class="eyebrow">Choose a location</p><h2 id="reserve-location-heading">Where are you parking?</h2></div>
            </div>
            <?php if ($locations === []): ?>
                <div class="empty-state"><h2>No active parking locations</h2><p>An administrator must activate a location and add parking slots before you can reserve.</p></div>
            <?php else: ?>
                <div class="reserve-location-grid">
                    <?php foreach ($locations as $option): ?>
                        <?php $isSelectedLocation = (int) $option['location_id'] === $locationId; ?>
                        <a class="reserve-location-card<?= $isSelectedLocation ? ' is-selected' : '' ?>"
                            href="reservations.php?location_id=<?= (int) $option['location_id'] ?>&amp;start_time=<?= rawurlencode($startInput) ?>">
                            <span class="reserve-location-icon" aria-hidden="true"><i class="bi bi-geo-alt"></i></span>
                            <span class="reserve-location-main">
                                <strong><?= h((string) $option['location_name']) ?></strong>
                                <small><?= h((string) $option['location_code']) ?> <span aria-hidden="true">·</span> <?= h((string) $option['parking_type']) ?> <span aria-hidden="true">·</span> <?= h(substr((string) $option['opening_time'], 0, 5)) ?>–<?= h(substr((string) $option['closing_time'], 0, 5)) ?> <span aria-hidden="true">·</span> <?= (int) $option['slot_count'] ?> / <?= $settings['max_slots_per_location'] ?> slots</small>
                            </span>
                            <span class="location-status-badge location-status-badge--<?= strtolower((string) $option['status']) ?>"><?= h((string) $option['status']) ?></span>
                            <?php if ($isSelectedLocation): ?>
                                <span class="reserve-location-availability"><?= count($availableSlotIds) ?> available</span>
                            <?php else: ?>
                                <span class="reserve-location-select">Select <i class="bi bi-arrow-right" aria-hidden="true"></i></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <form class="reservation-filter panel" method="get" action="reservations.php">
            <div class="field">
                <label for="location_id">Parking location</label>
                <select id="location_id" name="location_id" required>
                    <?php foreach ($locations as $option): ?>
                        <option value="<?= (int) $option['location_id'] ?>"<?= (int) $option['location_id'] === $locationId ? ' selected' : '' ?>><?= h((string) $option['location_name'] . ' · ' . (string) $option['location_code']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="start_time">Arrival date and time</label>
                <input id="start_time" name="start_time" type="datetime-local" value="<?= h($startInput) ?>" required>
                <span class="field-hint"><?= h(reservation_arrival_window_message(
                    $startTime,
                    $settings['reservation_early_arrival_minutes'],
                    $settings['reservation_grace_minutes']
                )) ?></span>
            </div>
            <button class="button button-secondary" type="submit">Show availability</button>
        </form>

        <?php if ($locations === []): ?>
            <div class="empty-state"><h2>No active parking locations</h2><p>An administrator must activate a location and add parking slots before you can reserve.</p></div>
        <?php elseif ($location === null): ?>
            <div class="empty-state"><h2>Location unavailable</h2><p>That location is inactive or unavailable. Choose an active location and try again.</p></div>
        <?php else: ?>
            <section class="panel reservation-location-panel">
                <div class="section-title-row">
                    <div>
                        <p class="eyebrow"><?= h((string) $location['parking_type']) ?> · <?= h((string) $location['location_code']) ?></p>
                        <h2><?= h((string) $location['location_name']) ?></h2>
                        <p class="field-hint"><?= h((string) $location['address']) ?> · <?= h(substr((string) $location['opening_time'], 0, 5)) ?>–<?= h(substr((string) $location['closing_time'], 0, 5)) ?></p>
                    </div>
                    <span><?= (int) $location['slot_count'] ?> / <?= $settings['max_slots_per_location'] ?> slots · <?= count($availableSlotIds) ?> available for selected time</span>
                </div>
                <div class="reservation-slot-legend" aria-label="Slot statuses">
                    <span><i class="reservation-legend-dot is-available"></i>Available</span>
                    <span><i class="reservation-legend-dot is-reserved"></i>Reserved</span>
                    <span><i class="reservation-legend-dot is-occupied"></i>Occupied</span>
                    <span><i class="reservation-legend-dot is-maintenance"></i>Maintenance</span>
                </div>
                <?php
                $hasFloors = false;
                $slotsByFloor = [];
                foreach ($slots as $slot) {
                    $floor = $slot['floor'] !== null ? trim((string) $slot['floor']) : '';
                    if ($floor !== '') {
                        $hasFloors = true;
                    }
                    $floorLabel = $floor !== '' ? $floor : 'Unassigned floor';
                    $slotsByFloor[$floorLabel][] = $slot;
                }
                ?>
                <?php if ($slots === []): ?>
                    <div class="empty-state empty-state-compact"><h2>No slots at this location</h2><p>An administrator can add spaces from slot management.</p></div>
                <?php else: ?>
                    <div class="reservation-slot-groups">
                        <?php foreach ($slotsByFloor as $floorLabel => $floorSlots): ?>
                            <section class="reservation-slot-floor">
                                <?php if ($hasFloors): ?><h3><?= h($floorLabel) ?></h3><?php endif; ?>
                                <div class="reservation-slot-grid">
                                    <?php foreach ($floorSlots as $slot): ?>
                                        <?php
                                        $slotId = (int) $slot['slot_id'];
                                        $isAvailable = in_array($slotId, $availableSlotIds, true);
                                        $statusLabel = (string) $slot['status'];
                                        if ($statusLabel === 'Available' && (int) $slot['has_active_session'] === 1) {
                                            $statusLabel = 'Occupied';
                                        } elseif ($statusLabel === 'Available' && in_array($slotId, $overlappingSlotIds, true)) {
                                            $statusLabel = 'Reserved';
                                        }
                                        if ($isAvailable) {
                                            $statusLabel = 'Available';
                                        }
                                        $statusClass = strtolower(str_replace(' ', '-', $statusLabel));
                                        $slotUrl = 'reservations.php?location_id=' . (int) $locationId
                                            . '&start_time=' . rawurlencode($startInput)
                                            . '&slot_id=' . $slotId . '#reservation-form';
                                        ?>
                                        <article class="reservation-slot-tile reservation-slot-tile--<?= h($statusClass) ?>">
                                            <div class="reservation-slot-tile-heading">
                                                <strong><?= h((string) $slot['slot_number']) ?></strong>
                                                <span><?= h((string) $slot['slot_type']) ?></span>
                                            </div>
                                            <span class="reservation-slot-badge reservation-slot-badge--<?= h($statusClass) ?>">
                                                <i class="bi bi-circle-fill" aria-hidden="true"></i><?= h($statusLabel) ?>
                                            </span>
                                            <?php if ($isAvailable): ?>
                                                <a class="button button-primary button-small" href="<?= h($slotUrl) ?>">Select</a>
                                            <?php endif; ?>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="panel form-panel reservation-create-panel" id="reservation-form">
                <p class="eyebrow">Confirm your arrival</p>
                <h2>Reservation details</h2>
                <?php if ($vehicles === []): ?>
                    <div class="empty-state empty-state-compact">
                        <h2>Register a vehicle first</h2>
                        <p>A reservation must be attached to a vehicle in your account.</p>
                        <a class="button button-primary" href="vehicles.php">Manage vehicles</a>
                    </div>
                <?php elseif ($availableSlotIds === []): ?>
                    <div class="empty-state empty-state-compact"><h2>No available slots</h2><p>Choose another arrival time or parking location.</p></div>
                <?php else: ?>
                    <?php
                    $requestedSlot = is_string($_GET['slot_id'] ?? null)
                        ? filter_var($_GET['slot_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                        : false;
                    if ($requestedSlot === false && $_SERVER['REQUEST_METHOD'] === 'POST') {
                        $requestedSlot = filter_var($selectedSlotId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    }
                    $selectedSlot = $requestedSlot !== false && in_array((int) $requestedSlot, $availableSlotIds, true)
                        ? (int) $requestedSlot
                        : $availableSlotIds[0];
                    ?>
                    <form method="post" action="reservations.php#reservation-form">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="location_id" value="<?= (int) $locationId ?>">
                        <input type="hidden" name="start_time" value="<?= h($startInput) ?>">
                        <div class="field">
                            <label for="slot_id">Available slot</label>
                            <select id="slot_id" name="slot_id" required>
                                <?php foreach ($slots as $slot): ?>
                                    <?php if (in_array((int) $slot['slot_id'], $availableSlotIds, true)): ?>
                                        <option value="<?= (int) $slot['slot_id'] ?>"<?= (int) $slot['slot_id'] === $selectedSlot ? ' selected' : '' ?>><?= h((string) $slot['slot_number'] . ' · ' . $slot['slot_type'] . ($slot['floor'] !== null ? ' · ' . $slot['floor'] : '')) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <p class="reservation-sheet-summary">Selected location <strong><?= h((string) $location['location_name']) ?></strong></p>
                        <div class="field">
                            <label for="vehicle_id">Registered vehicle</label>
                            <select id="vehicle_id" name="vehicle_id" required>
                                <?php foreach ($vehicles as $vehicle): ?>
                                    <option value="<?= (int) $vehicle['vehicle_id'] ?>"<?= $selectedVehicleId === (string) $vehicle['vehicle_id'] ? ' selected' : '' ?>><?= h((string) $vehicle['plate_number'] . ' · ' . $vehicle['vehicle_type']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <p class="reservation-summary">Arrival: <strong><?= h($startTime->format('M j, Y · g:i A')) ?></strong><br><?= h(reservation_arrival_window_message(
                            $startTime,
                            $settings['reservation_early_arrival_minutes'],
                            $settings['reservation_grace_minutes']
                        )) ?></p>
                        <button class="button button-primary button-full" type="submit">Confirm reservation</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($qrDataUri !== null && $qrReservationId !== null): ?>
            <section class="panel reservation-qr-panel" aria-label="Reservation QR code">
                <div><p class="eyebrow">Reservation #<?= $qrReservationId ?></p><h2>Your arrival QR code</h2><p>This code stays the same until you regenerate it and expires when the arrival window closes.</p><p class="scanner-token-value">Manual token: <code><?= h((string) $qrTokenValue) ?></code></p></div>
                <img src="<?= h($qrDataUri) ?>" alt="One-time reservation QR code">
            </section>
        <?php endif; ?>

        <section class="reservations-list-section" id="my-reservations">
            <div class="section-title-row"><h2>My reservations</h2><span><?= count($reservations) ?></span></div>
            <?php if ($reservations === []): ?>
                <div class="empty-state"><h2>No reservations yet</h2><p>Confirmed reservations will appear here with their status and arrival time.</p></div>
            <?php else: ?>
                <div class="reservation-card-list">
                    <?php foreach ($reservations as $reservation): ?>
                        <?php
                        $reservationStatus = (string) $reservation['status'];
                        $reservationStart = new DateTimeImmutable((string) $reservation['start_time']);
                        $cancelBlockReason = reservation_cancellation_block_reason(
                            $reservationStatus,
                            $reservationStart,
                            $settings['cancellation_cutoff_minutes']
                        );
                        $canCancel = $cancelBlockReason === null;
                        $cancelStatusMessage = reservation_cancellation_timing_message(
                            $reservationStatus,
                            $reservationStart,
                            $settings['cancellation_cutoff_minutes']
                        );
                        $arrivalWindow = reservation_arrival_window(
                            $reservationStart,
                            $settings['reservation_early_arrival_minutes'],
                            $settings['reservation_grace_minutes']
                        );
                        ?>
                        <article class="reservation-card">
                            <div class="reservation-card-heading">
                                <div><p class="eyebrow"><?= h((string) $reservation['location_name']) ?></p><h3><?= h((string) $reservation['slot_number']) ?><?= $reservation['floor'] !== null ? ' · ' . h((string) $reservation['floor']) : '' ?></h3></div>
                                <span class="booking-status booking-status--<?= h(strtolower($reservationStatus)) ?>"><?= h($reservationStatus) ?></span>
                            </div>
                            <dl class="booking-facts">
                                <div><dt>Vehicle</dt><dd><?= h((string) $reservation['plate_number']) ?> · <?= h((string) $reservation['vehicle_type']) ?></dd></div>
                                <div><dt>Arrival</dt><dd><?= h($reservationStart->format('M j, Y · g:i A')) ?></dd></div>
                                <div><dt>Arrival window</dt><dd><?= h(reservation_arrival_window_message(
                                    $reservationStart,
                                    $settings['reservation_early_arrival_minutes'],
                                    $settings['reservation_grace_minutes']
                                )) ?></dd></div>
                            </dl>
                            <?php if (is_string($reservation['cancellation_reason'] ?? null) && $reservation['cancellation_reason'] !== ''): ?>
                                <p class="field-hint">Cancellation reason: <?= h((string) $reservation['cancellation_reason']) ?></p>
                            <?php endif; ?>
                            <div class="reservation-card-actions">
                                <?php if (in_array($reservationStatus, ['Pending', 'Confirmed'], true) && $arrivalWindow['closes_at'] >= new DateTimeImmutable('now')): ?>
                                    <form method="post" action="reservations.php" data-loading-form>
                                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="show_qr">
                                        <input type="hidden" name="reservation_id" value="<?= (int) $reservation['reservation_id'] ?>">
                                        <button class="button button-primary button-small" type="submit"><i class="bi bi-qr-code" aria-hidden="true"></i>Show QR</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canCancel): ?>
                                    <button class="button button-danger button-small" type="button"
                                        data-cancel-reservation-id="<?= (int) $reservation['reservation_id'] ?>"
                                        data-slot="<?= h((string) $reservation['slot_number'] . ($reservation['floor'] !== null ? ' · ' . $reservation['floor'] : '')) ?>"
                                        data-location="<?= h((string) $reservation['location_name']) ?>"
                                        data-arrival="<?= h($reservationStart->format('M j, Y · g:i A')) ?>"
                                        aria-haspopup="dialog"><i class="bi bi-x-circle" aria-hidden="true"></i>Cancel reservation</button>
                                <?php else: ?>
                                    <button class="button button-danger button-small" type="button" disabled aria-disabled="true"
                                        aria-describedby="cancel-reason-<?= (int) $reservation['reservation_id'] ?>"><i class="bi bi-lock" aria-hidden="true"></i>Cancel reservation</button>
                                <?php endif; ?>
                                <?php if (in_array($reservationStatus, ['Pending', 'Confirmed'], true) && $arrivalWindow['closes_at'] >= new DateTimeImmutable('now')): ?>
                                    <details class="reservation-more">
                                        <summary class="button button-ghost button-small" aria-label="More reservation actions" title="More actions"><i class="bi bi-three-dots" aria-hidden="true"></i></summary>
                                        <div class="reservation-more-menu">
                                            <button class="reservation-more-menu-item" type="button"
                                                data-regenerate-reservation-qr="<?= (int) $reservation['reservation_id'] ?>"
                                                aria-haspopup="dialog"><i class="bi bi-arrow-repeat" aria-hidden="true"></i>Regenerate QR</button>
                                        </div>
                                    </details>
                                <?php endif; ?>
                            </div>
                            <p id="cancel-reason-<?= (int) $reservation['reservation_id'] ?>" class="reservation-cancellation-note"><i class="bi bi-info-circle" aria-hidden="true"></i><?= h($cancelStatusMessage) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </section>
</main>
<dialog class="reservation-qr-confirmation" data-regenerate-qr-dialog aria-labelledby="regenerate-qr-title">
    <form method="post" action="reservations.php" data-loading-form>
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="regenerate_qr">
        <input type="hidden" name="reservation_id" value="" data-regenerate-reservation-id>
        <h2 id="regenerate-qr-title">Regenerate reservation QR?</h2>
        <p>The current code will stop working immediately. Any saved or printed copy must be replaced.</p>
        <div class="reservation-card-actions">
            <button class="button button-secondary" type="button" data-close-regenerate-dialog>Keep current QR</button>
            <button class="button button-danger-solid" type="submit"><i class="bi bi-arrow-repeat" aria-hidden="true"></i>Regenerate QR</button>
        </div>
    </form>
</dialog>
<dialog class="reservation-qr-confirmation" data-cancel-reservation-dialog aria-labelledby="cancel-reservation-title">
    <form method="post" action="reservations.php" data-loading-form>
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="cancel">
        <input type="hidden" name="reservation_id" value="" data-cancel-reservation-id-input>
        <h2 id="cancel-reservation-title">Cancel this reservation?</h2>
        <p data-cancel-reservation-summary>Review the reservation details before cancelling.</p>
        <div class="reservation-card-actions">
            <button class="button button-secondary" type="button" data-close-cancel-dialog>Keep reservation</button>
            <button class="button button-danger-solid" type="submit"><i class="bi bi-x-circle" aria-hidden="true"></i>Yes, cancel</button>
        </div>
    </form>
</dialog>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        var dialog = document.querySelector('[data-regenerate-qr-dialog]');
        var reservationIdInput = document.querySelector('[data-regenerate-reservation-id]');
        if (dialog instanceof HTMLDialogElement && reservationIdInput instanceof HTMLInputElement) {
            document.querySelectorAll('[data-regenerate-reservation-qr]').forEach(function (button) {
                button.addEventListener('click', function () {
                    reservationIdInput.value = button.getAttribute('data-regenerate-reservation-qr') || '';
                    var menu = button.closest('details');
                    if (menu instanceof HTMLDetailsElement) {
                        menu.open = false;
                    }
                    dialog.showModal();
                });
            });
            document.querySelector('[data-close-regenerate-dialog]').addEventListener('click', function () {
                dialog.close();
            });
        }

        var cancelDialog = document.querySelector('[data-cancel-reservation-dialog]');
        var cancelIdInput = document.querySelector('[data-cancel-reservation-id-input]');
        var cancelSummary = document.querySelector('[data-cancel-reservation-summary]');
        if (
            cancelDialog instanceof HTMLDialogElement
            && cancelIdInput instanceof HTMLInputElement
            && cancelSummary instanceof HTMLElement
        ) {
            document.querySelectorAll('button[data-cancel-reservation-id]').forEach(function (button) {
                button.addEventListener('click', function () {
                    cancelIdInput.value = button.dataset.cancelReservationId || '';
                    cancelSummary.textContent = button.dataset.slot + ' at ' + button.dataset.location
                        + ' · ' + button.dataset.arrival;
                    cancelDialog.showModal();
                });
            });
            document.querySelector('[data-close-cancel-dialog]').addEventListener('click', function () {
                cancelDialog.close();
            });
        }

        document.querySelectorAll('form[data-loading-form]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.submitting === 'true') {
                    event.preventDefault();
                    return;
                }
                form.dataset.submitting = 'true';
                var button = event.submitter;
                if (!(button instanceof HTMLButtonElement)) {
                    return;
                }
                button.setAttribute('aria-busy', 'true');
                button.setAttribute('aria-disabled', 'true');
                button.disabled = true;
                var icon = button.querySelector('i.bi');
                var spinner = document.createElement('span');
                spinner.className = 'button-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                if (icon) {
                    icon.replaceWith(spinner);
                } else {
                    button.prepend(spinner);
                }
            });
        });
    });
</script>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
