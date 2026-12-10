<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'system_settings.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'qr_tokens.php';

function reservation_expiry(DateTimeInterface $startTime, int $graceMinutes): DateTimeImmutable
{
    if ($graceMinutes < 0) {
        throw new InvalidArgumentException('Reservation grace minutes cannot be negative.');
    }

    return DateTimeImmutable::createFromInterface($startTime)
        ->modify('+' . $graceMinutes . ' minutes');
}

function reservation_fits_location_hours(
    DateTimeInterface $startTime,
    DateTimeInterface $endTime,
    string $openingTime,
    string $closingTime
): bool {
    if (preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $openingTime) === 1) {
        $openingTime .= ':00';
    }
    if (preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $closingTime) === 1) {
        $closingTime .= ':00';
    }
    if (
        preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', $openingTime) !== 1
        || preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', $closingTime) !== 1
    ) {
        return false;
    }

    $start = DateTimeImmutable::createFromInterface($startTime);
    $end = DateTimeImmutable::createFromInterface($endTime);
    if ($start->format('Y-m-d') !== $end->format('Y-m-d') || $openingTime >= $closingTime) {
        return false;
    }

    return $start->format('H:i:s') >= $openingTime
        && $end->format('H:i:s') <= $closingTime;
}

function reservation_may_be_cancelled(
    DateTimeInterface $startTime,
    int $cutoffMinutes,
    ?DateTimeInterface $now = null
): bool {
    if ($cutoffMinutes < -1) {
        throw new InvalidArgumentException('Cancellation cutoff must be -1 or greater.');
    }
    if ($cutoffMinutes === -1) {
        return false;
    }

    $currentTime = $now === null
        ? new DateTimeImmutable('now')
        : DateTimeImmutable::createFromInterface($now);

    $start = DateTimeImmutable::createFromInterface($startTime);
    $cutoff = $currentTime->modify('+' . $cutoffMinutes . ' minutes');

    return $cutoffMinutes === 0 ? $start > $cutoff : $start >= $cutoff;
}

function expire_parkwise_reservations(PDO $pdo, ?int $graceMinutes = null): int
{
    if ($graceMinutes === null) {
        $settings = load_parkwise_system_settings($pdo);
        $graceMinutes = $settings['reservation_grace_minutes'];
    }
    if ($graceMinutes < 0) {
        throw new InvalidArgumentException('Reservation grace minutes cannot be negative.');
    }

    $interval = (string) $graceMinutes;
    $expiredSlots = $pdo->prepare(
        "SELECT DISTINCT slot_id
        FROM reservations
        WHERE status IN ('Pending', 'Confirmed')
            AND start_time <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL {$interval} MINUTE)
        ORDER BY slot_id"
    );
    $expiredSlots->execute();
    $slotIds = $expiredSlots->fetchAll(PDO::FETCH_COLUMN);
    $expiredCount = 0;

    foreach ($slotIds as $slotId) {
        $pdo->beginTransaction();
        try {
            $lockSlot = $pdo->prepare(
                'SELECT slot_id FROM parking_slots WHERE slot_id = :slot_id FOR UPDATE'
            );
            $lockSlot->execute(['slot_id' => (int) $slotId]);
            if ($lockSlot->fetchColumn() === false) {
                $pdo->commit();
                continue;
            }

            $expiredReservations = $pdo->prepare(
                "SELECT reservation_id
                FROM reservations
                WHERE slot_id = :slot_id
                    AND status IN ('Pending', 'Confirmed')
                    AND start_time <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL {$interval} MINUTE)
                FOR UPDATE"
            );
            $expiredReservations->execute(['slot_id' => (int) $slotId]);
            $reservationIds = array_map('intval', $expiredReservations->fetchAll(PDO::FETCH_COLUMN));

            if ($reservationIds !== []) {
                $expireReservation = $pdo->prepare(
                    "UPDATE reservations
                    SET status = 'Expired'
                    WHERE reservation_id = :reservation_id
                        AND status IN ('Pending', 'Confirmed')"
                );
                $expireQrCodes = $pdo->prepare(
                    "UPDATE qr_codes
                    SET status = 'Expired'
                    WHERE reservation_id = :reservation_id
                        AND token_type = 'Reservation'
                        AND status = 'Active'"
                );

                foreach ($reservationIds as $reservationId) {
                    $expireReservation->execute(['reservation_id' => $reservationId]);
                    if ($expireReservation->rowCount() === 1) {
                        $expireQrCodes->execute(['reservation_id' => $reservationId]);
                        record_activity($pdo, null, 'reservation_expired');
                        $expiredCount++;
                    }
                }

                $releaseSlot = $pdo->prepare(
                    "UPDATE parking_slots
                    SET status = 'Available'
                    WHERE slot_id = :slot_id
                        AND status = 'Reserved'
                        AND NOT EXISTS (
                            SELECT 1
                            FROM reservations AS r
                            WHERE r.slot_id = :reservation_slot_id
                                AND r.status IN ('Pending', 'Confirmed', 'Checked-in')
                                AND r.start_time <= CURRENT_TIMESTAMP
                                AND r.end_time > CURRENT_TIMESTAMP
                        )
                        AND NOT EXISTS (
                            SELECT 1
                            FROM parking_sessions AS ps
                            WHERE ps.slot_id = :session_slot_id
                                AND ps.status = 'Active'
                                AND ps.exit_time IS NULL
                        )"
                );
                $releaseSlot->execute([
                    'slot_id' => (int) $slotId,
                    'reservation_slot_id' => (int) $slotId,
                    'session_slot_id' => (int) $slotId,
                ]);
            }

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    return $expiredCount;
}

function create_parkwise_reservation(
    PDO $pdo,
    int $customerId,
    int $vehicleId,
    int $slotId,
    DateTimeImmutable $startTime,
    int $graceMinutes,
    ?int $expectedLocationId = null
): array {
    if (
        $customerId < 1
        || $vehicleId < 1
        || $slotId < 1
        || ($expectedLocationId !== null && $expectedLocationId < 1)
    ) {
        throw new InvalidArgumentException('Customer, vehicle, slot, and location IDs must be positive.');
    }
    if ($startTime <= new DateTimeImmutable('now')) {
        throw new InvalidArgumentException('Reservation time must be in the future.');
    }

    $expiry = reservation_expiry($startTime, $graceMinutes);
    $endTime = $expiry > $startTime ? $expiry : $startTime->modify('+1 second');

    $pdo->beginTransaction();
    try {
        $lockSlot = $pdo->prepare(
            'SELECT s.slot_id, s.status, s.location_id,
                l.status AS location_status, l.opening_time, l.closing_time
            FROM parking_slots AS s
            INNER JOIN parking_locations AS l ON l.location_id = s.location_id
            WHERE s.slot_id = :slot_id
            FOR UPDATE'
        );
        $lockSlot->execute(['slot_id' => $slotId]);
        $slot = $lockSlot->fetch();
        if ($slot === false || $slot['status'] !== 'Available') {
            throw new DomainException('That slot is not available for reservations.');
        }
        if (
            $slot['location_status'] !== 'Active'
            || ($expectedLocationId !== null && (int) $slot['location_id'] !== $expectedLocationId)
        ) {
            throw new DomainException('Choose an active parking location and one of its slots.');
        }
        if (!reservation_fits_location_hours(
            $startTime,
            $endTime,
            (string) $slot['opening_time'],
            (string) $slot['closing_time']
        )) {
            throw new DomainException("The reservation arrival window must fall within the location's operating hours.");
        }

        $vehicle = $pdo->prepare(
            'SELECT vehicle_id
            FROM vehicles
            WHERE vehicle_id = :vehicle_id AND user_id = :user_id
            FOR UPDATE'
        );
        $vehicle->execute([
            'vehicle_id' => $vehicleId,
            'user_id' => $customerId,
        ]);
        if ($vehicle->fetchColumn() === false) {
            throw new DomainException('Choose a vehicle registered to your account.');
        }

        $activeSession = $pdo->prepare(
            "SELECT session_id
            FROM parking_sessions
            WHERE slot_id = :slot_id
                AND status = 'Active'
                AND exit_time IS NULL
            LIMIT 1
            FOR UPDATE"
        );
        $activeSession->execute(['slot_id' => $slotId]);
        if ($activeSession->fetchColumn() !== false) {
            throw new DomainException('That slot currently has a vehicle parked in it.');
        }

        $overlap = $pdo->prepare(
            "SELECT reservation_id
            FROM reservations
            WHERE slot_id = :slot_id
                AND status IN ('Pending', 'Confirmed', 'Checked-in')
                AND start_time < :candidate_end
                AND end_time > :candidate_start
            LIMIT 1
            FOR UPDATE"
        );
        $overlap->execute([
            'slot_id' => $slotId,
            'candidate_end' => $endTime->format('Y-m-d H:i:s'),
            'candidate_start' => $startTime->format('Y-m-d H:i:s'),
        ]);
        if ($overlap->fetchColumn() !== false) {
            throw new DomainException('That slot already has a reservation during this time.');
        }

        $insert = $pdo->prepare(
            "INSERT INTO reservations (
                user_id, vehicle_id, slot_id, start_time, end_time, status
            ) VALUES (
                :user_id, :vehicle_id, :slot_id, :start_time, :end_time, 'Confirmed'
            )"
        );
        $insert->execute([
            'user_id' => $customerId,
            'vehicle_id' => $vehicleId,
            'slot_id' => $slotId,
            'start_time' => $startTime->format('Y-m-d H:i:s'),
            'end_time' => $endTime->format('Y-m-d H:i:s'),
        ]);
        $reservationId = (int) $pdo->lastInsertId();
        $qrToken = create_temporary_qr_token(
            $pdo,
            $vehicleId,
            'reservation',
            $reservationId,
            $expiry
        );
        record_activity($pdo, $customerId, 'reservation_created');
        $pdo->commit();

        return [
            'reservation_id' => $reservationId,
            'qr_token' => $qrToken,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function cancel_parkwise_reservation(
    PDO $pdo,
    int $customerId,
    int $reservationId,
    int $cutoffMinutes
): void {
    if ($customerId < 1 || $reservationId < 1) {
        throw new InvalidArgumentException('Customer and reservation IDs must be positive.');
    }
    if ($cutoffMinutes < -1) {
        throw new InvalidArgumentException('Cancellation cutoff must be -1 or greater.');
    }

    $pdo->beginTransaction();
    try {
        $reservation = $pdo->prepare(
            'SELECT reservation_id, start_time, status
            FROM reservations
            WHERE reservation_id = :reservation_id AND user_id = :user_id
            FOR UPDATE'
        );
        $reservation->execute([
            'reservation_id' => $reservationId,
            'user_id' => $customerId,
        ]);
        $row = $reservation->fetch();
        if ($row === false) {
            throw new DomainException('Reservation was not found.');
        }
        if (!in_array($row['status'], ['Pending', 'Confirmed'], true)) {
            throw new DomainException('This reservation can no longer be cancelled.');
        }
        if (!reservation_may_be_cancelled(
            new DateTimeImmutable((string) $row['start_time']),
            $cutoffMinutes
        )) {
            throw new DomainException('The cancellation cutoff has passed for this reservation.');
        }

        $cancel = $pdo->prepare(
            "UPDATE reservations
            SET status = 'Cancelled'
            WHERE reservation_id = :reservation_id AND user_id = :user_id"
        );
        $cancel->execute([
            'reservation_id' => $reservationId,
            'user_id' => $customerId,
        ]);
        $revokeQr = $pdo->prepare(
            "UPDATE qr_codes
            SET status = 'Revoked'
            WHERE reservation_id = :reservation_id
                AND token_type = 'Reservation'
                AND status = 'Active'"
        );
        $revokeQr->execute(['reservation_id' => $reservationId]);
        record_activity($pdo, $customerId, 'reservation_cancelled');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function issue_parkwise_reservation_qr(PDO $pdo, int $customerId, int $reservationId): string
{
    if ($customerId < 1 || $reservationId < 1) {
        throw new InvalidArgumentException('Customer and reservation IDs must be positive.');
    }

    $settings = load_parkwise_system_settings($pdo);
    $pdo->beginTransaction();
    try {
        $reservation = $pdo->prepare(
            'SELECT reservation_id, vehicle_id, start_time, status
            FROM reservations
            WHERE reservation_id = :reservation_id AND user_id = :user_id
            FOR UPDATE'
        );
        $reservation->execute([
            'reservation_id' => $reservationId,
            'user_id' => $customerId,
        ]);
        $row = $reservation->fetch();
        if ($row === false || !in_array($row['status'], ['Pending', 'Confirmed'], true)) {
            throw new DomainException('This reservation does not have an active QR code.');
        }

        $expiry = reservation_expiry(
            new DateTimeImmutable((string) $row['start_time']),
            $settings['reservation_grace_minutes']
        );
        if ($expiry <= new DateTimeImmutable('now')) {
            throw new DomainException('The reservation arrival window has expired.');
        }

        $revokeQr = $pdo->prepare(
            "UPDATE qr_codes
            SET status = 'Revoked'
            WHERE reservation_id = :reservation_id
                AND token_type = 'Reservation'
                AND status = 'Active'"
        );
        $revokeQr->execute(['reservation_id' => $reservationId]);

        $token = create_temporary_qr_token(
            $pdo,
            (int) $row['vehicle_id'],
            'reservation',
            $reservationId,
            $expiry
        );
        record_activity($pdo, $customerId, 'reservation_qr_reissued');
        $pdo->commit();

        return $token;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
