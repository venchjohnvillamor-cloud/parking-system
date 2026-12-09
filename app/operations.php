<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'booking.php';

function active_parking_rate(PDO $pdo): array
{
    $statement = $pdo->prepare(
        'SELECT id, first_period_hours, first_period_amount, additional_hour_amount
        FROM parking_rates
        WHERE is_active = :active AND effective_from <= CURRENT_TIMESTAMP
        ORDER BY effective_from DESC, id DESC
        LIMIT 1
        FOR UPDATE'
    );
    $statement->execute(['active' => 1]);
    $rate = $statement->fetch();
    if ($rate === false) {
        throw new RuntimeException('No active parking rate is configured.');
    }

    return $rate;
}

function amount_to_cents(string $amount): int
{
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $matches)) {
        throw new UnexpectedValueException('Parking rate amount is not a valid decimal.');
    }

    return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
}

function parking_fee_cents(int $durationSeconds, array $rate): int
{
    $firstHours = (int) $rate['rate_first_period_hours'];
    $firstAmount = amount_to_cents((string) $rate['rate_first_period_amount']);
    $extraHourAmount = amount_to_cents((string) $rate['rate_additional_hour_amount']);
    $firstPeriodSeconds = $firstHours * 3600;

    if ($durationSeconds <= $firstPeriodSeconds) {
        return $firstAmount;
    }

    $extraSeconds = $durationSeconds - $firstPeriodSeconds;
    $extraHours = intdiv($extraSeconds + 3599, 3600);

    return $firstAmount + ($extraHours * $extraHourAmount);
}

function format_cents(int $amountInCents): string
{
    return number_format($amountInCents / 100, 2, '.', ',');
}

function rate_snapshot_from_row(array $row): array
{
    return [
        'rate_first_period_hours' => (int) $row['first_period_hours'],
        'rate_first_period_amount' => (string) $row['first_period_amount'],
        'rate_additional_hour_amount' => (string) $row['additional_hour_amount'],
    ];
}

function lock_booking_and_slot(PDO $pdo, int $bookingId): ?array
{
    $slotIdQuery = $pdo->prepare('SELECT slot_id FROM bookings WHERE id = :id');
    $slotIdQuery->execute(['id' => $bookingId]);
    $slotId = $slotIdQuery->fetchColumn();
    if ($slotId === false) {
        return null;
    }

    $lockSlot = $pdo->prepare('SELECT id, status FROM parking_slots WHERE id = :id FOR UPDATE');
    $lockSlot->execute(['id' => $slotId]);
    $slot = $lockSlot->fetch();
    if ($slot === false) {
        return null;
    }

    $lockBooking = $pdo->prepare('SELECT * FROM bookings WHERE id = :id FOR UPDATE');
    $lockBooking->execute(['id' => $bookingId]);
    $booking = $lockBooking->fetch();
    if ($booking === false) {
        return null;
    }

    $booking['locked_slot_status'] = $slot['status'];

    return $booking;
}

function check_in_reservation(PDO $pdo, int $bookingId, int $guardId): ?string
{
    $pdo->beginTransaction();

    try {
        $booking = lock_booking_and_slot($pdo, $bookingId);
        if ($booking === null) {
            throw new DomainException('Reservation was not found.');
        }
        if ($booking['status'] !== 'reserved' || $booking['locked_slot_status'] !== 'reserved') {
            throw new DomainException('This reservation is no longer waiting for check-in.');
        }
        if ($booking['expires_at'] === null || strtotime((string) $booking['expires_at']) <= time()) {
            throw new DomainException('This reservation has expired.');
        }
        if ($booking['scheduled_at'] !== null && strtotime((string) $booking['scheduled_at']) > time()) {
            throw new DomainException('Check-in is not available before the booked arrival time.');
        }

        $rate = rate_snapshot_from_row(active_parking_rate($pdo));
        $updateBooking = $pdo->prepare(
            "UPDATE bookings
            SET status = :occupied,
                checked_in_at = CURRENT_TIMESTAMP,
                checked_in_by = :guard_id,
                rate_first_period_hours = :first_hours,
                rate_first_period_amount = :first_amount,
                rate_additional_hour_amount = :additional_amount
            WHERE id = :id AND status = :reserved"
        );
        $updateBooking->execute([
            'occupied' => 'occupied',
            'guard_id' => $guardId,
            'first_hours' => $rate['rate_first_period_hours'],
            'first_amount' => $rate['rate_first_period_amount'],
            'additional_amount' => $rate['rate_additional_hour_amount'],
            'id' => $bookingId,
            'reserved' => 'reserved',
        ]);
        if ($updateBooking->rowCount() !== 1) {
            throw new DomainException('This reservation could not be checked in. Refresh and try again.');
        }

        $updateSlot = $pdo->prepare(
            'UPDATE parking_slots SET status = :occupied WHERE id = :id AND status = :reserved'
        );
        $updateSlot->execute([
            'occupied' => 'occupied',
            'id' => $booking['slot_id'],
            'reserved' => 'reserved',
        ]);
        if ($updateSlot->rowCount() !== 1) {
            throw new DomainException('The slot state changed. No check-in was recorded.');
        }

        $pdo->commit();

        return null;
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function create_walk_in(PDO $pdo, int $slotId, string $plateNumber, int $guardId): array
{
    $pdo->beginTransaction();

    try {
        $lockSlot = $pdo->prepare(
            'SELECT id, status FROM parking_slots WHERE id = :id AND is_enabled = :enabled FOR UPDATE'
        );
        $lockSlot->execute(['id' => $slotId, 'enabled' => 1]);
        $slot = $lockSlot->fetch();
        if ($slot === false || $slot['status'] !== 'available') {
            throw new DomainException('That slot is not available for a walk-in.');
        }

        $rate = rate_snapshot_from_row(active_parking_rate($pdo));
        $updateSlot = $pdo->prepare(
            'UPDATE parking_slots SET status = :occupied WHERE id = :id AND status = :available AND is_enabled = :enabled'
        );
        $updateSlot->execute([
            'occupied' => 'occupied',
            'id' => $slotId,
            'available' => 'available',
            'enabled' => 1,
        ]);
        if ($updateSlot->rowCount() !== 1) {
            throw new DomainException('That slot is no longer available.');
        }

        $insert = $pdo->prepare(
            "INSERT INTO bookings (
                slot_id, driver_id, plate_number, booking_type, status,
                booking_time, checked_in_at, checked_in_by,
                rate_first_period_hours, rate_first_period_amount, rate_additional_hour_amount
            ) VALUES (
                :slot_id, NULL, :plate_number, :booking_type, :status,
                CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :guard_id,
                :first_hours, :first_amount, :additional_amount
            )"
        );
        $insert->execute([
            'slot_id' => $slotId,
            'plate_number' => $plateNumber,
            'booking_type' => 'walk_in',
            'status' => 'occupied',
            'guard_id' => $guardId,
            'first_hours' => $rate['rate_first_period_hours'],
            'first_amount' => $rate['rate_first_period_amount'],
            'additional_amount' => $rate['rate_additional_hour_amount'],
        ]);
        $bookingId = (int) $pdo->lastInsertId();
        $pdo->commit();

        return ['booking_id' => $bookingId, 'error' => null];
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return ['booking_id' => null, 'error' => $exception->getMessage()];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function driver_demo_payment(PDO $pdo, int $bookingId, int $driverId): ?string
{
    $pdo->beginTransaction();

    try {
        $booking = lock_booking_and_slot($pdo, $bookingId);
        if ($booking === null || (int) $booking['driver_id'] !== $driverId) {
            throw new DomainException('Booking was not found.');
        }
        if ($booking['status'] !== 'occupied') {
            throw new DomainException('Payment is available after check-in.');
        }
        if ($booking['payment_status'] === 'paid') {
            throw new DomainException('This booking is already paid.');
        }

        $durationQuery = $pdo->prepare(
            'SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, checked_in_at, CURRENT_TIMESTAMP)) FROM bookings WHERE id = :id'
        );
        $durationQuery->execute(['id' => $bookingId]);
        $duration = (int) $durationQuery->fetchColumn();
        $rate = [
            'rate_first_period_hours' => $booking['rate_first_period_hours'],
            'rate_first_period_amount' => $booking['rate_first_period_amount'],
            'rate_additional_hour_amount' => $booking['rate_additional_hour_amount'],
        ];
        $amount = format_cents(parking_fee_cents($duration, $rate));

        $update = $pdo->prepare(
            "UPDATE bookings
            SET amount = :amount,
                payment_method = :method,
                payment_status = :paid,
                paid_at = CURRENT_TIMESTAMP,
                paid_confirmed_by = NULL
            WHERE id = :id AND status = :occupied AND payment_status = :unpaid"
        );
        $update->execute([
            'amount' => $amount,
            'method' => 'gcash_demo',
            'paid' => 'paid',
            'id' => $bookingId,
            'occupied' => 'occupied',
            'unpaid' => 'unpaid',
        ]);
        if ($update->rowCount() !== 1) {
            throw new DomainException('Payment could not be recorded. Refresh and try again.');
        }

        $pdo->commit();

        return null;
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function checkout_booking(PDO $pdo, int $bookingId, int $guardId): ?string
{
    $pdo->beginTransaction();

    try {
        $booking = lock_booking_and_slot($pdo, $bookingId);
        if ($booking === null) {
            throw new DomainException('Occupied booking was not found.');
        }
        if ($booking['status'] !== 'occupied' || $booking['locked_slot_status'] !== 'occupied') {
            throw new DomainException('This vehicle is not currently parked in its slot.');
        }

        $durationQuery = $pdo->prepare(
            'SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, checked_in_at, CURRENT_TIMESTAMP)) FROM bookings WHERE id = :id'
        );
        $durationQuery->execute(['id' => $bookingId]);
        $duration = (int) $durationQuery->fetchColumn();
        $rate = [
            'rate_first_period_hours' => $booking['rate_first_period_hours'],
            'rate_first_period_amount' => $booking['rate_first_period_amount'],
            'rate_additional_hour_amount' => $booking['rate_additional_hour_amount'],
        ];
        $amount = format_cents(parking_fee_cents($duration, $rate));

        if ($booking['payment_status'] !== 'paid') {
            $payment = $pdo->prepare(
                "UPDATE bookings
                SET amount = :amount,
                    payment_method = :method,
                    payment_status = :paid,
                    paid_at = CURRENT_TIMESTAMP,
                    paid_confirmed_by = :guard_id
                WHERE id = :id AND status = :occupied AND payment_status = :unpaid"
            );
            $payment->execute([
                'amount' => $amount,
                'method' => 'cash',
                'paid' => 'paid',
                'guard_id' => $guardId,
                'id' => $bookingId,
                'occupied' => 'occupied',
                'unpaid' => 'unpaid',
            ]);
            if ($payment->rowCount() !== 1) {
                throw new DomainException('Cash payment could not be recorded.');
            }
        } else {
            $updateAmount = $pdo->prepare(
                'UPDATE bookings SET amount = :amount WHERE id = :id AND status = :occupied AND payment_status = :paid'
            );
            $updateAmount->execute([
                'amount' => $amount,
                'id' => $bookingId,
                'occupied' => 'occupied',
                'paid' => 'paid',
            ]);
        }

        $receiptNumber = sprintf('RCP-%s-%d-%s', date('ymd'), $bookingId, strtoupper(bin2hex(random_bytes(3))));
        $finishBooking = $pdo->prepare(
            "UPDATE bookings
            SET status = :completed,
                checked_out_at = CURRENT_TIMESTAMP,
                checked_out_by = :guard_id,
                receipt_number = :receipt
            WHERE id = :id AND status = :occupied AND payment_status = :paid"
        );
        $finishBooking->execute([
            'completed' => 'completed',
            'guard_id' => $guardId,
            'receipt' => $receiptNumber,
            'id' => $bookingId,
            'occupied' => 'occupied',
            'paid' => 'paid',
        ]);
        if ($finishBooking->rowCount() !== 1) {
            throw new DomainException('Check-out requires a confirmed payment.');
        }

        $freeSlot = $pdo->prepare(
            'UPDATE parking_slots SET status = :available WHERE id = :id AND status = :occupied'
        );
        $freeSlot->execute([
            'available' => 'available',
            'id' => $booking['slot_id'],
            'occupied' => 'occupied',
        ]);
        if ($freeSlot->rowCount() !== 1) {
            throw new DomainException('The slot could not be released. No check-out was recorded.');
        }

        $pdo->commit();

        return null;
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
