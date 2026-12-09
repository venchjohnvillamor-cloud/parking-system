<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('customer');
redirect_to_dashboard();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'booking.php';

expire_reservations($pdo);

$errors = [];
$plateNumber = '';
$scheduledInput = '';
$selectedSlotId = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $selectedSlotId = post_string('slot_id');
    $plateNumber = strtoupper(trim(post_string('plate_number')));
    $scheduledInput = post_string('scheduled_at');

    $slotId = filter_var($selectedSlotId, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($slotId === false) {
        $errors[] = 'Choose an available parking slot.';
    }
    if ($plateNumber === '' || strlen($plateNumber) > 20 || !preg_match('/^[A-Z0-9][A-Z0-9 -]{0,19}$/', $plateNumber)) {
        $errors[] = 'Enter a valid plate number using letters, numbers, spaces, or dashes (up to 20 characters).';
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduledInput, $timezone);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (
        $scheduledAt === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $scheduledAt->format('Y-m-d\TH:i') !== $scheduledInput
    ) {
        $errors[] = 'Choose a valid arrival date and time.';
    } elseif ($scheduledAt < new DateTimeImmutable('now', $timezone)) {
        $errors[] = 'Arrival time must be now or later.';
    }

    if ($errors === [] && $slotId !== false && $scheduledAt !== false) {
        $expiresAt = $scheduledAt->modify('+30 minutes');
        $qrToken = bin2hex(random_bytes(32));

        $pdo->beginTransaction();
        try {
            $lockSlot = $pdo->prepare(
                'SELECT id FROM parking_slots WHERE id = :id AND is_enabled = :enabled AND status = :available FOR UPDATE'
            );
            $lockSlot->execute([
                'id' => $slotId,
                'enabled' => 1,
                'available' => 'available',
            ]);

            if ($lockSlot->fetch() === false) {
                $pdo->rollBack();
                $errors[] = 'That slot is no longer available. Choose another slot and try again.';
            } else {
                $reserveSlot = $pdo->prepare(
                    'UPDATE parking_slots SET status = :reserved WHERE id = :id AND status = :available AND is_enabled = :enabled'
                );
                $reserveSlot->execute([
                    'reserved' => 'reserved',
                    'id' => $slotId,
                    'available' => 'available',
                    'enabled' => 1,
                ]);

                if ($reserveSlot->rowCount() !== 1) {
                    $pdo->rollBack();
                    $errors[] = 'That slot is no longer available. Choose another slot and try again.';
                } else {
                    $insert = $pdo->prepare(
                        "INSERT INTO bookings (
                            slot_id, driver_id, plate_number, booking_type, status,
                            scheduled_at, expires_at, qr_token
                        ) VALUES (
                            :slot_id, :driver_id, :plate_number, :booking_type, :status,
                            :scheduled_at, :expires_at, :qr_token
                        )"
                    );
                    $insert->execute([
                        'slot_id' => $slotId,
                        'driver_id' => (int) current_user()['id'],
                        'plate_number' => $plateNumber,
                        'booking_type' => 'reservation',
                        'status' => 'reserved',
                        'scheduled_at' => $scheduledAt->format('Y-m-d H:i:s'),
                        'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                        'qr_token' => $qrToken,
                    ]);

                    $bookingId = (int) $pdo->lastInsertId();
                    $pdo->commit();
                    redirect('my_bookings.php?created=' . $bookingId);
                }
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                $errors[] = 'That slot has just been reserved. Please choose another one.';
            } else {
                throw $exception;
            }
        }
    }
}

$availableQuery = $pdo->prepare(
    "SELECT id, slot_code, zone
    FROM parking_slots
    WHERE is_enabled = :enabled AND status = :status
    ORDER BY zone, slot_code"
);
$availableQuery->execute([
    'enabled' => 1,
    'status' => 'available',
]);
$availableSlots = $availableQuery->fetchAll();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $requestedSlot = $_GET['slot_id'] ?? null;
    $requestedSlotId = is_string($requestedSlot)
        ? filter_var($requestedSlot, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    if ($requestedSlotId !== false) {
        $selectedSlotId = (string) $requestedSlotId;
    }
}

$currentTime = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$now = $currentTime
    ->setTime((int) $currentTime->format('H'), (int) $currentTime->format('i'))
    ->modify('+1 minute');
$pageTitle = 'Reserve a parking slot';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell">
    <section class="booking-layout">
        <div class="intro">
            <p class="eyebrow">Driver reservation</p>
            <h1>Choose your space. We’ll save it for you.</h1>
            <p class="intro-copy">Your slot is held from the selected arrival time. Please check in within 30 minutes to keep your reservation.</p>
            <div class="trust-note"><span class="trust-dot" aria-hidden="true"></span>A unique QR reservation code is created after booking.</div>
        </div>
        <div class="panel form-panel">
            <p class="eyebrow">Book a slot</p>
            <h2>Plan your arrival</h2>
            <p class="form-subtitle">Choose an available space and enter your vehicle details.</p>
            <?php if ($errors !== []): ?>
                <div class="form-error" role="alert">
                    <?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($availableSlots === []): ?>
                <div class="empty-state empty-state-compact">
                    <h2>No available slots</h2>
                    <p>There are no spaces available to reserve right now.</p>
                    <a class="button button-secondary" href="slots.php">Check the slot map</a>
                </div>
            <?php else: ?>
                <form method="post" action="book.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <div class="field">
                        <label for="slot_id">Parking slot</label>
                        <select id="slot_id" name="slot_id" required>
                            <option value="">Select a slot</option>
                            <?php foreach ($availableSlots as $slot): ?>
                                <?php
                                $slotLabel = (string) $slot['slot_code'];
                                if ($slot['zone'] !== null && $slot['zone'] !== '') {
                                    $slotLabel .= ' · ' . $slot['zone'];
                                }
                                ?>
                                <option value="<?= (int) $slot['id'] ?>" <?= $selectedSlotId === (string) $slot['id'] ? 'selected' : '' ?>>
                                    <?= h($slotLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="plate_number">Vehicle plate number</label>
                        <input id="plate_number" name="plate_number" type="text" maxlength="20" pattern="[A-Za-z0-9][A-Za-z0-9 -]{0,19}" autocomplete="off" placeholder="ABC-1234" value="<?= h($plateNumber) ?>" required>
                    </div>
                    <div class="field">
                        <label for="scheduled_at">Arrival date and time</label>
                        <input id="scheduled_at" name="scheduled_at" type="datetime-local" min="<?= h($now->format('Y-m-d\TH:i')) ?>" value="<?= h($scheduledInput) ?>" required>
                        <span class="field-hint">Reservations expire 30 minutes after this time.</span>
                    </div>
                    <button class="button button-primary button-full" type="submit">Reserve this slot</button>
                </form>
            <?php endif; ?>
            <p class="form-switch"><a href="slots.php">Back to slot map</a></p>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
