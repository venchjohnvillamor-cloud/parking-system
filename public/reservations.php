<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('customer');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'reservations.php';
header('Cache-Control: no-store, private');

$settings = load_parkwise_system_settings($pdo);
expire_parkwise_reservations($pdo, $settings['reservation_grace_minutes']);

$customerId = (int) current_user()['user_id'];
$locationsQuery = $pdo->prepare(
    "SELECT location_id, location_name, location_code, address, parking_type,
        opening_time, closing_time, image_path, status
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
                throw new DomainException('Choose an available slot on the lot picture.');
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
            redirect('reservations.php?cancelled=1');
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

        throw new DomainException('Choose a valid reservation action.');
    } catch (DomainException | InvalidArgumentException $exception) {
        $errors[] = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            $errors[] = 'The slot or vehicle changed while booking. Refresh the lot picture and try again.';
        } else {
            throw $exception;
        }
    }
}

$slots = [];
$availableSlotIds = [];
$overlappingSlotIds = [];
if ($location !== null && $startTime > new DateTimeImmutable('now')) {
    $endTime = reservation_expiry($startTime, $settings['reservation_grace_minutes']);
    if ($endTime <= $startTime) {
        $endTime = $startTime->modify('+1 second');
    }
    $withinOperatingHours = reservation_fits_location_hours(
        $startTime,
        $endTime,
        (string) $location['opening_time'],
        (string) $location['closing_time']
    );
    if (!$withinOperatingHours && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $errors[] = 'Choose an arrival time whose reservation window falls within the location operating hours.';
    }
    $slotsQuery = $pdo->prepare(
        "SELECT s.slot_id, s.slot_number, s.slot_type, s.status,
            s.floor, s.pos_x, s.pos_y, s.`width`, s.`height`,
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
        "SELECT DISTINCT slot_id
        FROM reservations
        WHERE status IN ('Pending', 'Confirmed', 'Checked-in')
            AND start_time < :candidate_end
            AND end_time > :candidate_start"
    );
    $overlapQuery->execute([
        'candidate_end' => $endTime->format('Y-m-d H:i:s'),
        'candidate_start' => $startTime->format('Y-m-d H:i:s'),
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
    'SELECT r.reservation_id, r.start_time, r.end_time, r.status,
        s.slot_number, s.floor, l.location_name, v.plate_number, v.vehicle_type
    FROM reservations AS r
    INNER JOIN parking_slots AS s ON s.slot_id = r.slot_id
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    INNER JOIN vehicles AS v ON v.vehicle_id = r.vehicle_id
    WHERE r.user_id = :user_id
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
} elseif (is_string($_GET['qr'] ?? null)) {
    $notice = 'Your reservation QR code has been refreshed.';
}

$lotImagePath = 'assets/images/lot-placeholder.svg';
if (
    $location !== null
    && is_string($location['image_path'])
    && preg_match('~\Auploads/lots/[a-f0-9]{32}\.(?:jpg|png)\z~D', $location['image_path']) === 1
    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $location['image_path']))
) {
    $lotImagePath = $location['image_path'];
}

$pageTitle = 'Reservations';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell reservations-page">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Customer parking</p>
            <h1>Reserve a parking slot</h1>
            <p>Select your arrival time to see which spaces are free for that reservation window.</p>
        </div>
        <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>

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
                <span class="field-hint">The reservation is held for <?= (int) $settings['reservation_grace_minutes'] ?> minutes after arrival time.</span>
            </div>
            <button class="button button-secondary" type="submit">Show availability</button>
        </form>

        <?php if ($locations === []): ?>
            <div class="empty-state"><h2>No active parking locations</h2><p>An administrator must activate a location and add parking slots before you can reserve.</p></div>
        <?php elseif ($location === null): ?>
            <div class="empty-state"><h2>Location unavailable</h2><p>That location is inactive or unavailable. Choose an active location and try again.</p></div>
        <?php else: ?>
            <section class="panel reservation-lot-panel">
                <div class="section-title-row">
                    <div>
                        <p class="eyebrow"><?= h((string) $location['parking_type']) ?> · <?= h((string) $location['location_code']) ?></p>
                        <h2><?= h((string) $location['location_name']) ?></h2>
                        <p class="field-hint"><?= h((string) $location['address']) ?> · <?= h(substr((string) $location['opening_time'], 0, 5)) ?>–<?= h(substr((string) $location['closing_time'], 0, 5)) ?></p>
                    </div>
                    <span><?= count($availableSlotIds) ?> available for selected time</span>
                </div>
                <div class="reservation-lot-viewport">
                    <div class="reservation-lot-canvas">
                        <img src="<?= h($lotImagePath) ?>" alt="Parking lot layout for <?= h((string) $location['location_name']) ?>">
                        <?php foreach ($slots as $slot): ?>
                            <?php
                            if ($slot['pos_x'] === null || $slot['pos_y'] === null || $slot['width'] === null || $slot['height'] === null) {
                                continue;
                            }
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
                            $markerStatus = strtolower(str_replace(' ', '-', $statusLabel));
                            $slotStyle = 'left:' . h((string) $slot['pos_x']) . '%;top:' . h((string) $slot['pos_y'])
                                . '%;width:' . h((string) $slot['width']) . '%;height:' . h((string) $slot['height']) . '%;';
                            $slotUrl = 'reservations.php?location_id=' . (int) $locationId
                                . '&start_time=' . rawurlencode($startInput)
                                . '&slot_id=' . $slotId . '#reservation-form';
                            ?>
                            <?php if ($isAvailable): ?>
                                <a class="reservation-map-slot reservation-map-slot--available"
                                    href="<?= h($slotUrl) ?>" style="<?= $slotStyle ?>"
                                    aria-label="Slot <?= h((string) $slot['slot_number']) ?>, Available">
                                    <strong><?= h((string) $slot['slot_number']) ?></strong><span>Available</span>
                                </a>
                            <?php else: ?>
                                <span class="reservation-map-slot reservation-map-slot--<?= h($markerStatus) ?>"
                                    style="<?= $slotStyle ?>"
                                    aria-label="Slot <?= h((string) $slot['slot_number']) ?>, <?= h($statusLabel) ?>">
                                    <strong><?= h((string) $slot['slot_number']) ?></strong><span><?= h($statusLabel) ?></span>
                                </span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="reservation-map-legend" aria-label="Slot statuses">
                    <span><i class="reservation-legend-dot is-available"></i>Available</span>
                    <span><i class="reservation-legend-dot is-reserved"></i>Reserved</span>
                    <span><i class="reservation-legend-dot is-occupied"></i>Occupied</span>
                    <span><i class="reservation-legend-dot is-maintenance"></i>Maintenance</span>
                </div>
                <div class="reservation-slot-list">
                    <?php foreach ($slots as $slot): ?>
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
                        ?>
                        <article class="reservation-slot-row">
                            <strong><?= h((string) $slot['slot_number']) ?></strong>
                            <span><?= h((string) $slot['slot_type']) ?></span>
                            <?php if ($slot['floor'] !== null): ?><span><?= h((string) $slot['floor']) ?></span><?php endif; ?>
                            <span class="reservation-status-label"><?= h($statusLabel) ?></span>
                            <?php if ($isAvailable): ?>
                                <a class="table-link" href="reservations.php?location_id=<?= (int) $locationId ?>&amp;start_time=<?= rawurlencode($startInput) ?>&amp;slot_id=<?= $slotId ?>#reservation-form">Select</a>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($slots === []): ?><div class="empty-state empty-state-compact"><h2>No slots at this location</h2><p>An administrator can add spaces from slot management.</p></div><?php endif; ?>
                </div>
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
                        <div class="field">
                            <label for="vehicle_id">Registered vehicle</label>
                            <select id="vehicle_id" name="vehicle_id" required>
                                <?php foreach ($vehicles as $vehicle): ?>
                                    <option value="<?= (int) $vehicle['vehicle_id'] ?>"<?= $selectedVehicleId === (string) $vehicle['vehicle_id'] ? ' selected' : '' ?>><?= h((string) $vehicle['plate_number'] . ' · ' . $vehicle['vehicle_type']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <p class="reservation-summary">Arrival: <strong><?= h($startTime->format('M j, Y · g:i A')) ?></strong></p>
                        <button class="button button-primary button-full" type="submit">Confirm reservation</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($qrDataUri !== null && $qrReservationId !== null): ?>
            <section class="panel reservation-qr-panel" aria-label="Reservation QR code">
                <div><p class="eyebrow">Reservation #<?= $qrReservationId ?></p><h2>Your arrival QR code</h2><p>This one-time code expires at the end of the arrival grace period.</p><p class="scanner-token-value">Manual token: <code><?= h((string) $qrTokenValue) ?></code></p></div>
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
                        $canCancel = in_array($reservationStatus, ['Pending', 'Confirmed'], true)
                            && reservation_may_be_cancelled($reservationStart, $settings['cancellation_cutoff_minutes']);
                        $reservationExpiry = reservation_expiry($reservationStart, $settings['reservation_grace_minutes']);
                        ?>
                        <article class="reservation-card">
                            <div class="reservation-card-heading">
                                <div><p class="eyebrow"><?= h((string) $reservation['location_name']) ?></p><h3><?= h((string) $reservation['slot_number']) ?><?= $reservation['floor'] !== null ? ' · ' . h((string) $reservation['floor']) : '' ?></h3></div>
                                <span class="booking-status booking-status--<?= h(strtolower($reservationStatus)) ?>"><?= h($reservationStatus) ?></span>
                            </div>
                            <dl class="booking-facts">
                                <div><dt>Vehicle</dt><dd><?= h((string) $reservation['plate_number']) ?> · <?= h((string) $reservation['vehicle_type']) ?></dd></div>
                                <div><dt>Arrival</dt><dd><?= h($reservationStart->format('M j, Y · g:i A')) ?></dd></div>
                                <div><dt>Arrival window ends</dt><dd><?= h($reservationExpiry->format('M j, Y · g:i A')) ?></dd></div>
                            </dl>
                            <div class="reservation-card-actions">
                                <?php if (in_array($reservationStatus, ['Pending', 'Confirmed'], true) && $reservationExpiry > new DateTimeImmutable('now')): ?>
                                    <form method="post" action="reservations.php">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="show_qr">
                                        <input type="hidden" name="reservation_id" value="<?= (int) $reservation['reservation_id'] ?>">
                                        <button class="button button-secondary button-small" type="submit">Show / refresh QR</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canCancel): ?>
                                    <form method="post" action="reservations.php">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="cancel">
                                        <input type="hidden" name="reservation_id" value="<?= (int) $reservation['reservation_id'] ?>">
                                        <button class="button button-secondary button-small" type="submit">Cancel reservation</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
