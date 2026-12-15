<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fees.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'qr_tokens.php';

function available_entry_slots(PDO $pdo): array
{
    $statement = $pdo->prepare(
        "SELECT s.slot_id, s.slot_number, s.floor, s.slot_type, l.location_name
        FROM parking_slots AS s
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        WHERE l.status = 'Active'
            AND s.status = 'Available'
            AND NOT EXISTS (
                SELECT 1
                FROM parking_sessions AS ps
                WHERE ps.slot_id = s.slot_id
                    AND ps.status = 'Active'
                    AND ps.exit_time IS NULL
            )
            AND NOT EXISTS (
                SELECT 1
                FROM reservations AS r
                WHERE r.slot_id = s.slot_id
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
                    AND r.end_time > CURRENT_TIMESTAMP
            )
        ORDER BY l.location_name, s.slot_number, s.slot_id"
    );
    $statement->execute();

    return $statement->fetchAll();
}

function qr_scan_failure(PDO $pdo, int $attendantId, string $message): array
{
    record_activity($pdo, $attendantId, 'qr_scan_rejected');

    return [
        'ok' => false,
        'message' => $message,
    ];
}

function validate_active_qr_row(array $qr): void
{
    if ((int) ($qr['token_version'] ?? 0) < 1) {
        throw new DomainException('This QR code version is invalid.');
    }
    if ($qr['status'] !== 'Active' || (int) $qr['is_used'] !== 0) {
        throw new DomainException('This QR code has already been used or revoked.');
    }
    if (
        $qr['expires_at'] !== null
        && new DateTimeImmutable((string) $qr['expires_at']) <= new DateTimeImmutable('now')
    ) {
        throw new DomainException('This QR code has expired.');
    }
    if (!in_array($qr['token_type'], ['Vehicle', 'Reservation', 'Session'], true)) {
        throw new DomainException('This QR code type is not valid for parking operations.');
    }
    if ($qr['token_type'] === 'Vehicle') {
        if ($qr['expires_at'] !== null || (int) $qr['is_single_use'] !== 0) {
            throw new DomainException('This permanent vehicle QR code is invalid.');
        }
    } elseif ($qr['expires_at'] === null || (int) $qr['is_single_use'] !== 1) {
        throw new DomainException('This temporary QR code is not valid for scanning.');
    }
}

function lock_qr_by_id(PDO $pdo, int $qrId): array
{
    $statement = $pdo->prepare(
        'SELECT qr_id, vehicle_id, token_type, reservation_id, session_id,
            token_hash, token_version, expires_at, is_single_use, is_used, status
        FROM qr_codes
        WHERE qr_id = :qr_id
        FOR UPDATE'
    );
    $statement->execute(['qr_id' => $qrId]);
    $qr = $statement->fetch();
    if ($qr === false) {
        throw new DomainException('QR code was not found.');
    }

    validate_active_qr_row($qr);

    return $qr;
}

function lock_vehicle_record(PDO $pdo, int $vehicleId): array
{
    $vehicleQuery = $pdo->prepare(
        'SELECT vehicle_id, vehicle_type, plate_number
        FROM vehicles
        WHERE vehicle_id = :vehicle_id
        FOR UPDATE'
    );
    $vehicleQuery->execute(['vehicle_id' => $vehicleId]);
    $vehicle = $vehicleQuery->fetch();
    if ($vehicle === false) {
        throw new DomainException('The QR code is not linked to a registered vehicle.');
    }

    return $vehicle;
}

function lock_vehicle_for_entry(PDO $pdo, int $vehicleId): array
{
    $vehicle = lock_vehicle_record($pdo, $vehicleId);
    $activeVehicleSession = $pdo->prepare(
        "SELECT session_id
        FROM parking_sessions
        WHERE vehicle_id = :vehicle_id
            AND status = 'Active'
            AND exit_time IS NULL
        LIMIT 1
        FOR UPDATE"
    );
    $activeVehicleSession->execute(['vehicle_id' => $vehicleId]);
    if ($activeVehicleSession->fetchColumn() !== false) {
        throw new DomainException('This vehicle already has an active parking session.');
    }

    return $vehicle;
}

function mark_qr_token_used(PDO $pdo, int $qrId): void
{
    $statement = $pdo->prepare(
        "UPDATE qr_codes
        SET is_used = 1, used_at = CURRENT_TIMESTAMP, status = 'Used'
        WHERE qr_id = :qr_id AND status = 'Active' AND is_used = 0"
    );
    $statement->execute(['qr_id' => $qrId]);
    if ($statement->rowCount() !== 1) {
        throw new DomainException('This QR code was already processed.');
    }
}

function create_parking_session(
    PDO $pdo,
    array $qr,
    int $slotId,
    int $attendantId,
    ?int $reservationId = null,
    int $earlyArrivalMinutes = 15,
    int $graceMinutes = 30
): array {
    if ($earlyArrivalMinutes < 0 || $graceMinutes < 0) {
        throw new InvalidArgumentException('Reservation arrival window values cannot be negative.');
    }
    $earlyInterval = (string) $earlyArrivalMinutes;
    $graceInterval = (string) $graceMinutes;

    $vehicle = lock_vehicle_for_entry($pdo, (int) $qr['vehicle_id']);
    $lockSlot = $pdo->prepare(
        'SELECT s.slot_id, s.status, l.status AS location_status
        FROM parking_slots AS s
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        WHERE s.slot_id = :slot_id
        FOR UPDATE'
    );
    $lockSlot->execute(['slot_id' => $slotId]);
    $slot = $lockSlot->fetch();
    $allowedSlotStatuses = $reservationId === null
        ? ['Available']
        : ['Available', 'Reserved'];
    if ($slot === false || !in_array($slot['status'], $allowedSlotStatuses, true)) {
        throw new DomainException('That slot is not available for entry.');
    }
    if ($reservationId === null && $slot['location_status'] !== 'Active') {
        throw new DomainException('New walk-in entries are not accepted at this inactive location.');
    }

    $activeSlotSession = $pdo->prepare(
        "SELECT session_id
        FROM parking_sessions
        WHERE slot_id = :slot_id
            AND status = 'Active'
            AND exit_time IS NULL
        LIMIT 1
        FOR UPDATE"
    );
    $activeSlotSession->execute(['slot_id' => $slotId]);
    if ($activeSlotSession->fetchColumn() !== false) {
        throw new DomainException('That slot already has an active parking session.');
    }

    if ($reservationId === null) {
        $reservedSlot = $pdo->prepare(
            "SELECT r.reservation_id
            FROM reservations AS r
            WHERE r.slot_id = :slot_id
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
                AND r.end_time > CURRENT_TIMESTAMP
            LIMIT 1
            FOR UPDATE"
        );
        $reservedSlot->execute(['slot_id' => $slotId]);
        if ($reservedSlot->fetchColumn() !== false) {
            throw new DomainException('That slot is reserved. Assign a different available slot.');
        }
    }

    $insert = $pdo->prepare(
        "INSERT INTO parking_sessions (
            vehicle_id, slot_id, attendant_id, reservation_id, entry_time, status
        ) VALUES (
            :vehicle_id, :slot_id, :attendant_id, :reservation_id,
            CURRENT_TIMESTAMP, 'Active'
        )"
    );
    $insert->execute([
        'vehicle_id' => (int) $vehicle['vehicle_id'],
        'slot_id' => $slotId,
        'attendant_id' => $attendantId,
        'reservation_id' => $reservationId,
    ]);
    $sessionId = (int) $pdo->lastInsertId();

    $occupySlot = $pdo->prepare(
        "UPDATE parking_slots
        SET status = 'Occupied'
        WHERE slot_id = :slot_id AND status = :previous_status"
    );
    $occupySlot->execute([
        'slot_id' => $slotId,
        'previous_status' => (string) $slot['status'],
    ]);
    if ($occupySlot->rowCount() !== 1) {
        throw new DomainException('The slot status changed. No entry was recorded.');
    }

    if ($reservationId !== null) {
        $checkIn = $pdo->prepare(
            "UPDATE reservations
            SET status = 'Checked-in'
            WHERE reservation_id = :reservation_id
                AND status = 'Confirmed'
                AND start_time <= CURRENT_TIMESTAMP + (:early_interval * INTERVAL '1 minute')
                AND start_time >= CURRENT_TIMESTAMP - (:grace_interval * INTERVAL '1 minute')"
        );
        $checkIn->execute([
            'reservation_id' => $reservationId,
            'early_interval' => (int) $earlyInterval,
            'grace_interval' => (int) $graceInterval,
        ]);
        if ($checkIn->rowCount() !== 1) {
            throw new DomainException('This reservation is not within its check-in window.');
        }
    }

    if ((int) $qr['is_single_use'] === 1) {
        mark_qr_token_used($pdo, (int) $qr['qr_id']);
    }

    $sessionQrToken = create_temporary_qr_token(
        $pdo,
        (int) $vehicle['vehicle_id'],
        'session',
        $sessionId,
        (new DateTimeImmutable('now'))->modify('+365 days')
    );
    record_activity($pdo, $attendantId, 'parking_entry_recorded');

    return [
        'session_id' => $sessionId,
        'plate_number' => (string) $vehicle['plate_number'],
        'slot_id' => $slotId,
        'session_qr_token' => $sessionQrToken,
    ];
}

function current_session_fee_cents(PDO $pdo, array $session, string $exitTime): int
{
    $rateQuery = $pdo->prepare(
        'SELECT hourly_rate
        FROM parking_rates
        WHERE vehicle_type = :vehicle_type AND is_active = 1
        LIMIT 1'
    );
    $rateQuery->execute(['vehicle_type' => (string) $session['vehicle_type']]);
    $hourlyRate = $rateQuery->fetchColumn();
    if ($hourlyRate === false) {
        throw new DomainException('No active hourly rate is configured for this vehicle type.');
    }

    return calculate_parking_fee(
        (string) $session['entry_time'],
        $exitTime,
        (string) $session['vehicle_type'],
        [(string) $session['vehicle_type'] => (string) $hourlyRate]
    );
}

function active_session_checkout_result(
    PDO $pdo,
    array $session,
    string $token,
    int $attendantId,
    string $message
): array {
    $exitTimeQuery = $pdo->prepare('SELECT CURRENT_TIMESTAMP');
    $exitTimeQuery->execute();
    $exitTime = (new DateTimeImmutable((string) $exitTimeQuery->fetchColumn()))
        ->format('Y-m-d H:i:s');
    $feeCents = current_session_fee_cents($pdo, $session, $exitTime);
    $rateQuery = $pdo->prepare(
        'SELECT hourly_rate
        FROM parking_rates
        WHERE vehicle_type = :vehicle_type AND is_active = 1
        LIMIT 1'
    );
    $rateQuery->execute(['vehicle_type' => (string) $session['vehicle_type']]);
    $hourlyRate = $rateQuery->fetchColumn();
    if ($hourlyRate === false) {
        throw new DomainException('No active hourly rate is configured for this vehicle type.');
    }

    record_activity($pdo, $attendantId, 'qr_scan_checkout_quote_shown');

    return [
        'ok' => true,
        'type' => 'Session',
        'message' => $message,
        'session_id' => (int) $session['session_id'],
        'plate_number' => (string) $session['plate_number'],
        'fee_cents' => $feeCents,
        'hourly_rate' => (string) $hourlyRate,
        'token' => $token,
        'checkout_required' => true,
    ];
}

function scan_attendant_qr_token(
    PDO $pdo,
    string $rawToken,
    int $attendantId,
    int $earlyArrivalMinutes,
    int $graceMinutes
): array
{
    if ($earlyArrivalMinutes < 0 || $graceMinutes < 0) {
        throw new InvalidArgumentException('Reservation arrival window values cannot be negative.');
    }
    $graceInterval = (string) $graceMinutes;

    $token = strtolower(trim($rawToken));
    if (
        $attendantId < 1
        || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
    ) {
        return qr_scan_failure($pdo, $attendantId, 'Enter or scan a valid ParkEase QR token.');
    }

    $pdo->beginTransaction();
    try {
        $tokenHash = hash('sha256', $token);
        $probe = $pdo->prepare(
            'SELECT qr_id, vehicle_id, token_type, reservation_id, session_id
            FROM qr_codes
            WHERE token_hash = :token_hash'
        );
        $probe->execute(['token_hash' => $tokenHash]);
        $probeRow = $probe->fetch();
        if ($probeRow === false) {
            throw new DomainException('This QR code is not recognized.');
        }

        $slotId = null;
        $reservationContextId = null;
        if ($probeRow['token_type'] === 'Reservation' && $probeRow['reservation_id'] !== null) {
            $reservationContextId = (int) $probeRow['reservation_id'];
            $context = $pdo->prepare(
                'SELECT slot_id FROM reservations WHERE reservation_id = :reservation_id'
            );
            $context->execute(['reservation_id' => $reservationContextId]);
            $slotId = $context->fetchColumn();
        } elseif ($probeRow['token_type'] === 'Vehicle') {
            $context = $pdo->prepare(
                "SELECT reservation_id, slot_id
                FROM reservations
                WHERE vehicle_id = :vehicle_id
                    AND status = 'Confirmed'
                    AND start_time + (:grace_interval * INTERVAL '1 minute') >= CURRENT_TIMESTAMP
                ORDER BY start_time, reservation_id
                LIMIT 1"
            );
            $context->execute([
                'vehicle_id' => (int) $probeRow['vehicle_id'],
                'grace_interval' => (int) $graceInterval,
            ]);
            $currentReservation = $context->fetch();
            if ($currentReservation !== false) {
                $reservationContextId = (int) $currentReservation['reservation_id'];
                $slotId = (int) $currentReservation['slot_id'];
            }
        } elseif ($probeRow['token_type'] === 'Session' && $probeRow['session_id'] !== null) {
            $context = $pdo->prepare(
                'SELECT slot_id FROM parking_sessions WHERE session_id = :session_id'
            );
            $context->execute(['session_id' => (int) $probeRow['session_id']]);
            $slotId = $context->fetchColumn();
        }

        if ($slotId !== null && $slotId !== false) {
            $slotLock = $pdo->prepare(
                'SELECT slot_id FROM parking_slots WHERE slot_id = :slot_id FOR UPDATE'
            );
            $slotLock->execute(['slot_id' => (int) $slotId]);
            if ($slotLock->fetchColumn() === false) {
                throw new DomainException('The QR code is linked to a missing parking slot.');
            }
        }

        if ($reservationContextId !== null) {
            $reservation = $pdo->prepare(
                'SELECT reservation_id, vehicle_id, slot_id, start_time, end_time, status
                FROM reservations
                WHERE reservation_id = :reservation_id
                FOR UPDATE'
            );
            $reservation->execute(['reservation_id' => $reservationContextId]);
            $reservationRow = $reservation->fetch();
            if ($reservationRow === false) {
                throw new DomainException('The reservation for this QR code was not found.');
            }
        } else {
            $reservationRow = null;
        }

        if ($probeRow['token_type'] === 'Session' && $probeRow['session_id'] !== null) {
            $sessionLock = $pdo->prepare(
                'SELECT session_id FROM parking_sessions WHERE session_id = :session_id FOR UPDATE'
            );
            $sessionLock->execute(['session_id' => (int) $probeRow['session_id']]);
            if ($sessionLock->fetchColumn() === false) {
                throw new DomainException('The parking session for this QR code was not found.');
            }
        }

        $qr = lock_qr_by_id($pdo, (int) $probeRow['qr_id']);
        verify_qr_token_matches_row($token, $qr);
        if ($qr['token_type'] === 'Vehicle') {
            $vehicle = lock_vehicle_record($pdo, (int) $qr['vehicle_id']);
            $activeSessionProbe = $pdo->prepare(
                "SELECT session_id, slot_id
                FROM parking_sessions
                WHERE vehicle_id = :vehicle_id
                    AND status = 'Active'
                    AND exit_time IS NULL
                LIMIT 1"
            );
            $activeSessionProbe->execute(['vehicle_id' => (int) $qr['vehicle_id']]);
            $activeSessionContext = $activeSessionProbe->fetch();
            if ($activeSessionContext !== false) {
                $activeSlotQuery = $pdo->prepare(
                    'SELECT status
                    FROM parking_slots
                    WHERE slot_id = :slot_id
                    FOR UPDATE'
                );
                $activeSlotQuery->execute(['slot_id' => (int) $activeSessionContext['slot_id']]);
                $activeSlot = $activeSlotQuery->fetch();

                $sessionQuery = $pdo->prepare(
                    "SELECT ps.session_id, ps.vehicle_id, ps.slot_id, ps.entry_time, ps.exit_time, ps.status,
                        v.plate_number, v.vehicle_type
                    FROM parking_sessions AS ps
                    INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
                    WHERE ps.session_id = :session_id
                    FOR UPDATE"
                );
                $sessionQuery->execute(['session_id' => (int) $activeSessionContext['session_id']]);
                $session = $sessionQuery->fetch();
                if (
                    $activeSlot === false
                    || $activeSlot['status'] !== 'Occupied'
                    || $session === false
                    || (int) $session['vehicle_id'] !== (int) $qr['vehicle_id']
                    || (int) $session['slot_id'] !== (int) $activeSessionContext['slot_id']
                    || $session['status'] !== 'Active'
                    || $session['exit_time'] !== null
                ) {
                    throw new DomainException('The vehicle session changed. Rescan the vehicle QR and verify its parking status.');
                }

                $sessionQrToken = create_temporary_qr_token(
                    $pdo,
                    (int) $vehicle['vehicle_id'],
                    'session',
                    (int) $session['session_id'],
                    (new DateTimeImmutable('now'))->modify('+15 minutes')
                );
                $checkout = active_session_checkout_result(
                    $pdo,
                    $session,
                    $sessionQrToken,
                    $attendantId,
                    'This vehicle is already parked. Enter the payment details below to complete checkout.'
                );
                $pdo->commit();

                return $checkout;
            }

            $vehicle = lock_vehicle_for_entry($pdo, (int) $qr['vehicle_id']);
            if (
                $reservationRow !== null
                && (int) $reservationRow['vehicle_id'] === (int) $qr['vehicle_id']
                && $reservationRow['status'] === 'Confirmed'
            ) {
                $reservationStart = new DateTimeImmutable((string) $reservationRow['start_time']);
                $arrivalWindow = reservation_arrival_window(
                    $reservationStart,
                    $earlyArrivalMinutes,
                    $graceMinutes
                );
                $now = new DateTimeImmutable('now');
                if ($now < $arrivalWindow['opens_at'] || $now > $arrivalWindow['closes_at']) {
                    throw new DomainException(reservation_arrival_window_message(
                        $reservationStart,
                        $earlyArrivalMinutes,
                        $graceMinutes
                    ));
                }

                $entry = create_parking_session(
                    $pdo,
                    $qr,
                    (int) $reservationRow['slot_id'],
                    $attendantId,
                    (int) $reservationRow['reservation_id'],
                    $earlyArrivalMinutes,
                    $graceMinutes
                );
                $consumeReservationQr = $pdo->prepare(
                    "UPDATE qr_codes
                    SET is_used = 1, used_at = CURRENT_TIMESTAMP, status = 'Used'
                    WHERE reservation_id = :reservation_id
                        AND token_type = 'Reservation'
                        AND is_single_use = 1
                        AND is_used = 0
                        AND status = 'Active'"
                );
                $consumeReservationQr->execute([
                    'reservation_id' => (int) $reservationRow['reservation_id'],
                ]);
                record_activity($pdo, $attendantId, 'qr_scan_reserved_vehicle_entry_success');
                $pdo->commit();

                return [
                    'ok' => true,
                    'type' => 'Reservation',
                    'message' => 'Vehicle matched its confirmed reservation and was checked in.',
                    'plate_number' => $entry['plate_number'],
                    'session_id' => $entry['session_id'],
                    'session_qr_token' => $entry['session_qr_token'],
                ];
            }

            $slots = available_entry_slots($pdo);
            record_activity($pdo, $attendantId, 'qr_scan_vehicle_valid');
            $pdo->commit();

            return [
                'ok' => true,
                'type' => 'Vehicle',
                'message' => $slots === []
                    ? 'Vehicle QR is valid, but no parking slot is currently available.'
                    : 'Vehicle verified. Assign an available slot to record entry.',
                'plate_number' => (string) $vehicle['plate_number'],
                'vehicle_type' => (string) $vehicle['vehicle_type'],
                'vehicle_id' => (int) $vehicle['vehicle_id'],
                'token' => $token,
                'available_slots' => $slots,
            ];
        }

        if ($qr['token_type'] === 'Reservation') {
            if (
                $reservationRow === null
                || (int) $reservationRow['vehicle_id'] !== (int) $qr['vehicle_id']
                || (int) $reservationRow['slot_id'] !== (int) $slotId
                || $reservationRow['status'] !== 'Confirmed'
            ) {
                throw new DomainException('This reservation is not confirmed or does not match the QR code.');
            }
            if (
                new DateTimeImmutable('now') < reservation_arrival_window(
                    new DateTimeImmutable((string) $reservationRow['start_time']),
                    $earlyArrivalMinutes,
                    $graceMinutes
                )['opens_at']
                || new DateTimeImmutable('now') > reservation_arrival_window(
                    new DateTimeImmutable((string) $reservationRow['start_time']),
                    $earlyArrivalMinutes,
                    $graceMinutes
                )['closes_at']
            ) {
                throw new DomainException(reservation_arrival_window_message(
                    new DateTimeImmutable((string) $reservationRow['start_time']),
                    $earlyArrivalMinutes,
                    $graceMinutes
                ));
            }

            $entry = create_parking_session(
                $pdo,
                $qr,
                (int) $reservationRow['slot_id'],
                $attendantId,
                (int) $reservationRow['reservation_id'],
                $earlyArrivalMinutes,
                $graceMinutes
            );
            record_activity($pdo, $attendantId, 'qr_scan_reservation_entry_success');
            $pdo->commit();

            return [
                'ok' => true,
                'type' => 'Reservation',
                'message' => 'Reservation checked in. The vehicle is now parked.',
                'plate_number' => $entry['plate_number'],
                'session_id' => $entry['session_id'],
                'session_qr_token' => $entry['session_qr_token'],
            ];
        }

        $sessionQuery = $pdo->prepare(
            "SELECT ps.session_id, ps.vehicle_id, ps.slot_id, ps.entry_time, ps.exit_time, ps.status,
                v.plate_number, v.vehicle_type
            FROM parking_sessions AS ps
            INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
            WHERE ps.session_id = :session_id
            FOR UPDATE"
        );
        $sessionQuery->execute(['session_id' => (int) $qr['session_id']]);
        $session = $sessionQuery->fetch();
        if (
            $session === false
            || (int) $session['vehicle_id'] !== (int) $qr['vehicle_id']
            || (int) $session['slot_id'] !== (int) $slotId
            || $session['status'] !== 'Active'
            || $session['exit_time'] !== null
        ) {
            throw new DomainException('This session QR code is not linked to an active parking session.');
        }

        $checkout = active_session_checkout_result(
            $pdo,
            $session,
            $token,
            $attendantId,
            'Session verified. Record payment to complete checkout.'
        );
        $pdo->commit();

        return $checkout;
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return qr_scan_failure($pdo, $attendantId, $exception->getMessage());
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception->getCode() === '23000') {
            return qr_scan_failure(
                $pdo,
                $attendantId,
                'This vehicle or slot already has an active session. Refresh and verify the current parking state.'
            );
        }
        throw $exception;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function confirm_vehicle_entry(PDO $pdo, string $rawToken, int $slotId, int $attendantId): array
{
    $token = strtolower(trim($rawToken));
    if (
        $attendantId < 1
        || $slotId < 1
        || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
    ) {
        record_activity($pdo, $attendantId, 'vehicle_entry_rejected');

        return [
            'ok' => false,
            'message' => 'Scan a valid vehicle QR code and select an available slot.',
        ];
    }

    $pdo->beginTransaction();
    try {
        $slotLock = $pdo->prepare(
            'SELECT slot_id FROM parking_slots WHERE slot_id = :slot_id FOR UPDATE'
        );
        $slotLock->execute(['slot_id' => $slotId]);
        if ($slotLock->fetchColumn() === false) {
            throw new DomainException('Choose an available parking slot.');
        }

        $tokenQuery = $pdo->prepare(
            'SELECT qr_id FROM qr_codes WHERE token_hash = :token_hash'
        );
        $tokenQuery->execute(['token_hash' => hash('sha256', $token)]);
        $qrId = $tokenQuery->fetchColumn();
        if ($qrId === false) {
            throw new DomainException('Vehicle QR code was not found.');
        }
        $qr = lock_qr_by_id($pdo, (int) $qrId);
        verify_qr_token_matches_row($token, $qr);
        if ($qr['token_type'] !== 'Vehicle' || (int) $qr['is_single_use'] !== 0) {
            throw new DomainException('Scan a permanent vehicle QR code to assign a walk-in slot.');
        }

        $entry = create_parking_session($pdo, $qr, $slotId, $attendantId);
        record_activity($pdo, $attendantId, 'vehicle_entry_confirmed');
        $pdo->commit();

        return [
            'ok' => true,
            'type' => 'Entry',
            'message' => 'Vehicle entry recorded and the slot is now occupied.',
            'plate_number' => $entry['plate_number'],
            'session_id' => $entry['session_id'],
            'session_qr_token' => $entry['session_qr_token'],
        ];
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        record_activity($pdo, $attendantId, 'vehicle_entry_rejected');

        return [
            'ok' => false,
            'message' => $exception->getMessage(),
        ];
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception->getCode() === '23000') {
            record_activity($pdo, $attendantId, 'vehicle_entry_rejected');

            return [
                'ok' => false,
                'message' => 'This vehicle or slot already has an active session.',
            ];
        }
        throw $exception;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
