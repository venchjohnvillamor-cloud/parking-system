<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'operations.php';

$testCountQuery = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE is_test_data = :test_data');
$testCountQuery->execute(['test_data' => 1]);
if ((int) $testCountQuery->fetchColumn() > 0) {
    fwrite(STDERR, "Test bookings already exist. The demo seeder will not add duplicates.\n");
    exit(1);
}

$slotsQuery = $pdo->prepare('SELECT id FROM parking_slots ORDER BY id');
$slotsQuery->execute();
$slotIds = array_map('intval', $slotsQuery->fetchAll(PDO::FETCH_COLUMN));
if ($slotIds === []) {
    fwrite(STDERR, "Add at least one parking slot in the admin area before seeding demo data.\n");
    exit(1);
}

$rate = rate_snapshot_from_row(active_parking_rate($pdo));
$timezone = new DateTimeZone('Asia/Manila');
$now = new DateTimeImmutable('now', $timezone);
$today = $now->setTime(0, 0);
$insert = $pdo->prepare(
    "INSERT INTO bookings (
        slot_id, driver_id, plate_number, booking_type, status,
        booking_time, scheduled_at, expires_at, checked_in_at, checked_out_at,
        amount, rate_first_period_hours, rate_first_period_amount, rate_additional_hour_amount,
        payment_method, payment_status, paid_at, receipt_number, qr_token, is_test_data
    ) VALUES (
        :slot_id, NULL, :plate_number, :booking_type, :status,
        :booking_time, :scheduled_at, :expires_at, :checked_in_at, :checked_out_at,
        :amount, :first_hours, :first_amount, :additional_amount,
        :payment_method, :payment_status, :paid_at, :receipt_number, :qr_token, :test_data
    )"
);

$inserted = 0;
$pdo->beginTransaction();
try {
    for ($daysAgo = 29; $daysAgo >= 0; $daysAgo--) {
        $day = $today->modify('-' . $daysAgo . ' days');
        $slotCursors = [];
        foreach ($slotIds as $slotId) {
            $slotCursors[$slotId] = $day->setTime(5, 0);
        }

        for ($index = 0; $index < 4; $index++) {
            $isWalkIn = $index % 2 === 1;
            $durationMinutes = [90, 180, 210, 180][$index];
            $slotId = $slotIds[($daysAgo * 4 + $index) % count($slotIds)];
            $checkinAt = $slotCursors[$slotId];
            $checkoutAt = $checkinAt->modify('+' . $durationMinutes . ' minutes');
            if ($daysAgo === 0 && $checkoutAt > $now) {
                continue;
            }
            $slotCursors[$slotId] = $checkoutAt->modify('+15 minutes');

            $bookingTime = $isWalkIn ? $checkinAt : $checkinAt->modify('-15 minutes');
            $scheduledAt = $isWalkIn ? null : $bookingTime;
            $expiresAt = $isWalkIn ? null : $scheduledAt->modify('+30 minutes');
            $actualDuration = max(0, $checkoutAt->getTimestamp() - $checkinAt->getTimestamp());
            $amount = format_cents(parking_fee_cents($actualDuration, $rate));
            $paymentMethod = $index % 2 === 0 ? 'cash' : 'gcash_demo';
            $plate = sprintf('TST-%s-%02d', $day->format('ymd'), $index + 1);
            $receipt = sprintf('TEST-%s-%02d-%s', $day->format('ymd'), $index + 1, strtoupper(bin2hex(random_bytes(2))));

            $insert->execute([
                'slot_id' => $slotId,
                'plate_number' => $plate,
                'booking_type' => $isWalkIn ? 'walk_in' : 'reservation',
                'status' => 'completed',
                'booking_time' => $bookingTime->format('Y-m-d H:i:s'),
                'scheduled_at' => $scheduledAt?->format('Y-m-d H:i:s'),
                'expires_at' => $expiresAt?->format('Y-m-d H:i:s'),
                'checked_in_at' => $checkinAt->format('Y-m-d H:i:s'),
                'checked_out_at' => $checkoutAt->format('Y-m-d H:i:s'),
                'amount' => $amount,
                'first_hours' => $rate['rate_first_period_hours'],
                'first_amount' => $rate['rate_first_period_amount'],
                'additional_amount' => $rate['rate_additional_hour_amount'],
                'payment_method' => $paymentMethod,
                'payment_status' => 'paid',
                'paid_at' => $checkoutAt->format('Y-m-d H:i:s'),
                'receipt_number' => $receipt,
                'qr_token' => bin2hex(random_bytes(32)),
                'test_data' => 1,
            ]);
            $inserted++;
        }

        $expiredScheduledAt = $daysAgo === 0
            && $now < $day->setTime(2, 30)
            ? $day->modify('-1 day')->setTime(23, 0)
            : $day->setTime(2, 0);
        $expiredBookingTime = $expiredScheduledAt->modify('-15 minutes');
        $expiredAt = $expiredScheduledAt->modify('+30 minutes');
        $insert->execute([
            'slot_id' => $slotIds[($daysAgo * 4 + 4) % count($slotIds)],
            'plate_number' => sprintf('TST-%s-X', $day->format('ymd')),
            'booking_type' => 'reservation',
            'status' => 'expired',
            'booking_time' => $expiredBookingTime->format('Y-m-d H:i:s'),
            'scheduled_at' => $expiredScheduledAt->format('Y-m-d H:i:s'),
            'expires_at' => $expiredAt->format('Y-m-d H:i:s'),
            'checked_in_at' => null,
            'checked_out_at' => null,
            'amount' => '0.00',
            'first_hours' => null,
            'first_amount' => null,
            'additional_amount' => null,
            'payment_method' => null,
            'payment_status' => 'unpaid',
            'paid_at' => null,
            'receipt_number' => null,
            'qr_token' => bin2hex(random_bytes(32)),
            'test_data' => 1,
        ]);
        $inserted++;
    }

    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}

fwrite(STDOUT, sprintf("Inserted %d test bookings across the last 30 days.\n", $inserted));
