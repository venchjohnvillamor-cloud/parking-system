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

function reservation_arrival_window(
    DateTimeInterface $startTime,
    int $earlyArrivalMinutes,
    int $graceMinutes
): array {
    if ($earlyArrivalMinutes < 0) {
        throw new InvalidArgumentException('Early arrival minutes cannot be negative.');
    }

    $start = DateTimeImmutable::createFromInterface($startTime);

    return [
        'opens_at' => $start->modify('-' . $earlyArrivalMinutes . ' minutes'),
        'closes_at' => reservation_expiry($start, $graceMinutes),
    ];
}

function reservation_arrival_window_message(
    DateTimeInterface $startTime,
    int $earlyArrivalMinutes,
    int $graceMinutes
): string {
    $window = reservation_arrival_window($startTime, $earlyArrivalMinutes, $graceMinutes);
    $format = $window['opens_at']->format('Y-m-d') === $window['closes_at']->format('Y-m-d')
        ? 'g:i A'
        : 'M j, Y · g:i A';

    return 'You can arrive between ' . $window['opens_at']->format($format)
        . ' and ' . $window['closes_at']->format($format) . '.';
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

    return $start > $cutoff;
}

function reservation_cancellation_block_reason(
    string $status,
    DateTimeInterface $startTime,
    int $cutoffMinutes,
    ?DateTimeInterface $now = null
): ?string {
    if (!in_array($status, ['Pending', 'Confirmed'], true)) {
        return reservation_cancellation_timing_message($status, $startTime, $cutoffMinutes, $now);
    }
    if ($cutoffMinutes < -1) {
        throw new InvalidArgumentException('Cancellation cutoff must be -1 or greater.');
    }
    if ($cutoffMinutes === -1 || !reservation_may_be_cancelled($startTime, $cutoffMinutes, $now)) {
        return reservation_cancellation_timing_message($status, $startTime, $cutoffMinutes, $now);
    }

    return null;
}

function reservation_cancellation_timing_message(
    string $status,
    DateTimeInterface $startTime,
    int $cutoffMinutes,
    ?DateTimeInterface $now = null
): string {
    if (!in_array($status, ['Pending', 'Confirmed'], true)) {
        return match ($status) {
            'Checked-in' => 'This reservation has been checked in and cannot be cancelled.',
            'Completed' => 'Completed reservations cannot be cancelled.',
            'Cancelled' => 'This reservation is already cancelled.',
            'Expired' => 'Expired reservations cannot be cancelled.',
            default => 'This reservation can no longer be cancelled.',
        };
    }
    if ($cutoffMinutes < -1) {
        throw new InvalidArgumentException('Cancellation cutoff must be -1 or greater.');
    }
    if ($cutoffMinutes === -1) {
        return 'Customer cancellation is disabled for this reservation.';
    }

    $start = DateTimeImmutable::createFromInterface($startTime);
    $deadline = $start->modify('-' . $cutoffMinutes . ' minutes');
    $currentTime = $now === null
        ? new DateTimeImmutable('now')
        : DateTimeImmutable::createFromInterface($now);
    $state = $currentTime >= $deadline ? 'closed' : 'closes';
    $timeFormat = $deadline->format('Y-m-d') === $start->format('Y-m-d')
        ? 'g:i A'
        : 'M j, Y · g:i A';
    $message = 'Cancellation ' . $state . ' at ' . $deadline->format($timeFormat);

    return $cutoffMinutes === 0
        ? $message . ' (the reservation start time).'
        : $message . ', ' . $cutoffMinutes . ' minutes before the start time.';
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
            AND start_time < CURRENT_TIMESTAMP - (:interval * INTERVAL '1 minute')
        ORDER BY slot_id"
    );
    $expiredSlots->execute(['interval' => (int) $interval]);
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
                    AND start_time < CURRENT_TIMESTAMP - (:interval * INTERVAL '1 minute')
                FOR UPDATE"
            );
            $expiredReservations->execute([
                'slot_id' => (int) $slotId,
                'interval' => (int) $interval,
            ]);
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
                                AND (
                                    r.status IN ('Pending', 'Confirmed')
                                    OR (
                                        r.status = 'Checked-in'
                                        AND EXISTS (
                                            SELECT 1
                                            FROM parking_sessions AS rps
                                            WHERE rps.reservation_id = r.reservation_id
                                                AND rps.status = 'Active'
                                                AND rps.exit_time IS NULL
                                        )
                                    )
                                )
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
    int $earlyArrivalMinutes = 15,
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

    $arrivalWindow = reservation_arrival_window($startTime, $earlyArrivalMinutes, $graceMinutes);
    $expiry = $arrivalWindow['closes_at'];
    $endTime = $expiry > $startTime ? $expiry : $startTime->modify('+1 second');
    $earlyInterval = (string) $earlyArrivalMinutes;
    $graceInterval = (string) $graceMinutes;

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
            $arrivalWindow['opens_at'],
            $arrivalWindow['closes_at'],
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

        $activeVehicleReservation = $pdo->prepare(
            "SELECT r.reservation_id
            FROM reservations AS r
            WHERE r.vehicle_id = :vehicle_id
                AND (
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
            LIMIT 1
            FOR UPDATE"
        );
        $activeVehicleReservation->execute(['vehicle_id' => $vehicleId]);
        if ($activeVehicleReservation->fetchColumn() !== false) {
            throw new DomainException(
                'This vehicle already has an active reservation. Use another vehicle or cancel the existing reservation first.'
            );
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
            "SELECT r.reservation_id
            FROM reservations AS r
            WHERE r.slot_id = :slot_id
                AND (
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
                AND r.start_time + (:grace_interval * INTERVAL '1 minute') >= :candidate_start
            LIMIT 1
            FOR UPDATE"
        );
        $overlap->execute([
            'slot_id' => $slotId,
            'candidate_end' => $arrivalWindow['closes_at']->format('Y-m-d H:i:s'),
            'candidate_start' => $arrivalWindow['opens_at']->format('Y-m-d H:i:s'),
            'early_interval' => (int) $earlyInterval,
            'grace_interval' => (int) $graceInterval,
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
            $expiry->modify('+1 second')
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
        $slotLookup = $pdo->prepare(
            'SELECT slot_id
            FROM reservations
            WHERE reservation_id = :reservation_id AND user_id = :user_id'
        );
        $slotLookup->execute([
            'reservation_id' => $reservationId,
            'user_id' => $customerId,
        ]);
        $slotId = $slotLookup->fetchColumn();
        if ($slotId === false) {
            throw new DomainException('Reservation was not found.');
        }
        $lockSlot = $pdo->prepare(
            'SELECT slot_id FROM parking_slots WHERE slot_id = :slot_id FOR UPDATE'
        );
        $lockSlot->execute(['slot_id' => (int) $slotId]);
        if ($lockSlot->fetchColumn() === false) {
            throw new DomainException('The reservation slot was not found.');
        }

        $reservation = $pdo->prepare(
            'SELECT reservation_id, slot_id, start_time, status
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
        $blockReason = reservation_cancellation_block_reason(
            (string) $row['status'],
            new DateTimeImmutable((string) $row['start_time']),
            $cutoffMinutes
        );
        if ($blockReason !== null) {
            throw new DomainException($blockReason);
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
        release_reservation_slot_if_unused($pdo, (int) $row['slot_id']);
        record_activity($pdo, $customerId, 'reservation_cancelled');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function release_reservation_slot_if_unused(PDO $pdo, int $slotId): void
{
    $release = $pdo->prepare(
        "UPDATE parking_slots
        SET status = 'Available'
        WHERE slot_id = :slot_id
            AND status = 'Reserved'
            AND NOT EXISTS (
                SELECT 1
                FROM parking_sessions AS ps
                WHERE ps.slot_id = :session_slot_id
                    AND ps.status = 'Active'
                    AND ps.exit_time IS NULL
            )
            AND NOT EXISTS (
                SELECT 1
                FROM reservations AS r
                WHERE r.slot_id = :reservation_slot_id
                    AND (
                        r.status IN ('Pending', 'Confirmed')
                        OR (
                            r.status = 'Checked-in'
                            AND EXISTS (
                                SELECT 1
                                FROM parking_sessions AS rps
                                WHERE rps.reservation_id = r.reservation_id
                                    AND rps.status = 'Active'
                                    AND rps.exit_time IS NULL
                            )
                        )
                    )
            )"
    );
    $release->execute([
        'slot_id' => $slotId,
        'session_slot_id' => $slotId,
        'reservation_slot_id' => $slotId,
    ]);
}

function cancel_parkwise_reservation_as_admin(
    PDO $pdo,
    int $adminId,
    int $reservationId,
    string $reason
): void {
    $reason = trim($reason);
    if ($adminId < 1 || $reservationId < 1) {
        throw new InvalidArgumentException('Administrator and reservation IDs must be positive.');
    }
    if ($reason === '' || strlen($reason) > 500) {
        throw new DomainException('Enter an administrator cancellation reason of 1 to 500 characters.');
    }

    $pdo->beginTransaction();
    try {
        $slotLookup = $pdo->prepare(
            'SELECT slot_id FROM reservations WHERE reservation_id = :reservation_id'
        );
        $slotLookup->execute(['reservation_id' => $reservationId]);
        $slotId = $slotLookup->fetchColumn();
        if ($slotId === false) {
            throw new DomainException('Reservation was not found.');
        }
        $lockSlot = $pdo->prepare(
            'SELECT slot_id FROM parking_slots WHERE slot_id = :slot_id FOR UPDATE'
        );
        $lockSlot->execute(['slot_id' => (int) $slotId]);
        if ($lockSlot->fetchColumn() === false) {
            throw new DomainException('The reservation slot was not found.');
        }

        $reservation = $pdo->prepare(
            'SELECT reservation_id, slot_id, status
            FROM reservations
            WHERE reservation_id = :reservation_id
            FOR UPDATE'
        );
        $reservation->execute(['reservation_id' => $reservationId]);
        $row = $reservation->fetch();
        if ($row === false) {
            throw new DomainException('Reservation was not found.');
        }
        if (!in_array($row['status'], ['Pending', 'Confirmed'], true)) {
            throw new DomainException('Only Pending or Confirmed reservations can be cancelled by an administrator.');
        }

        $cancel = $pdo->prepare(
            "UPDATE reservations
            SET status = 'Cancelled', cancellation_reason = :reason
            WHERE reservation_id = :reservation_id
                AND status IN ('Pending', 'Confirmed')"
        );
        $cancel->execute([
            'reservation_id' => $reservationId,
            'reason' => $reason,
        ]);
        if ($cancel->rowCount() !== 1) {
            throw new DomainException('Reservation status changed before it could be cancelled.');
        }

        $revokeQr = $pdo->prepare(
            "UPDATE qr_codes
            SET status = 'Revoked'
            WHERE reservation_id = :reservation_id
                AND token_type = 'Reservation'
                AND status = 'Active'"
        );
        $revokeQr->execute(['reservation_id' => $reservationId]);
        release_reservation_slot_if_unused($pdo, (int) $row['slot_id']);
        record_activity($pdo, $adminId, 'reservation_cancelled_by_admin');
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
        if ($expiry < new DateTimeImmutable('now')) {
            throw new DomainException('The reservation arrival window has expired.');
        }

        $token = create_temporary_qr_token(
            $pdo,
            (int) $row['vehicle_id'],
            'reservation',
            $reservationId,
            $expiry->modify('+1 second')
        );
        $pdo->commit();

        return $token;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function regenerate_parkwise_reservation_qr(PDO $pdo, int $customerId, int $reservationId): string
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
            throw new DomainException('Only Pending or Confirmed reservations can have their QR regenerated.');
        }

        $expiry = reservation_expiry(
            new DateTimeImmutable((string) $row['start_time']),
            $settings['reservation_grace_minutes']
        );
        if ($expiry < new DateTimeImmutable('now')) {
            throw new DomainException('The reservation arrival window has expired.');
        }

        $history = $pdo->prepare(
            "SELECT token_version
            FROM qr_codes
            WHERE reservation_id = :reservation_id AND token_type = 'Reservation'
            ORDER BY token_version DESC, qr_id DESC
            FOR UPDATE"
        );
        $history->execute(['reservation_id' => $reservationId]);
        $versions = array_map('intval', $history->fetchAll(PDO::FETCH_COLUMN));
        $version = $versions === [] ? 1 : max($versions) + 1;
        if ($version > 4294967295) {
            throw new RuntimeException('The reservation QR version limit has been reached.');
        }

        $revokeQr = $pdo->prepare(
            "UPDATE qr_codes
            SET status = 'Revoked'
            WHERE reservation_id = :reservation_id
                AND token_type = 'Reservation'
                AND status = 'Active'"
        );
        $revokeQr->execute(['reservation_id' => $reservationId]);

        $token = create_temporary_qr_token_at_version(
            $pdo,
            (int) $row['vehicle_id'],
            'reservation',
            $reservationId,
            $expiry->modify('+1 second'),
            true,
            $version
        );
        record_activity($pdo, $customerId, 'reservation_qr_regenerated');
        $pdo->commit();

        return $token;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
