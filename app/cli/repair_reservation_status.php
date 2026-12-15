<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$completedReservations = $pdo->query(
    "SELECT r.reservation_id, ps.session_id,
        (
            SELECT MIN(p.payment_id)
            FROM payments AS p
            WHERE p.session_id = ps.session_id
                AND p.payment_status = 'Paid'
        ) AS payment_id
    FROM reservations AS r
    INNER JOIN parking_sessions AS ps ON ps.reservation_id = r.reservation_id
    WHERE r.status = 'Checked-in'
        AND ps.status = 'Completed'
        AND ps.exit_time IS NOT NULL
        AND EXISTS (
            SELECT 1
            FROM payments AS p
            WHERE p.session_id = ps.session_id
                AND p.payment_status = 'Paid'
        )
    ORDER BY r.reservation_id"
)->fetchAll();

$completeReservation = $pdo->prepare(
    "UPDATE reservations
    SET status = 'Completed'
    WHERE reservation_id = :reservation_id
        AND status = 'Checked-in'
        AND EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            WHERE ps.reservation_id = reservations.reservation_id
                AND ps.status = 'Completed'
                AND ps.exit_time IS NOT NULL
                AND EXISTS (
                    SELECT 1
                    FROM payments AS p
                    WHERE p.session_id = ps.session_id
                        AND p.payment_status = 'Paid'
                )
        )"
);

$changedReservations = 0;
foreach ($completedReservations as $reservation) {
    $pdo->beginTransaction();
    try {
        $completeReservation->execute([
            'reservation_id' => (int) $reservation['reservation_id'],
        ]);
        $changed = $completeReservation->rowCount() === 1;
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    if ($changed) {
        $changedReservations++;
        fwrite(
            STDOUT,
            'Changed reservation #' . (int) $reservation['reservation_id']
                . ': Checked-in -> Completed (session #'
                . (int) $reservation['session_id'] . ', paid payment #'
                . (int) $reservation['payment_id'] . ').' . PHP_EOL
        );
    }
}

$eligibleSlots = $pdo->query(
    "SELECT s.slot_id, s.slot_number, s.status, l.location_name
    FROM parking_slots AS s
    INNER JOIN parking_locations AS l ON l.location_id = s.location_id
    WHERE s.status IN ('Occupied', 'Reserved')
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
        )
    ORDER BY s.slot_id"
)->fetchAll();

$releaseSlot = $pdo->prepare(
    "UPDATE parking_slots AS s
    SET status = 'Available'
    WHERE s.slot_id = :slot_id
        AND s.status IN ('Occupied', 'Reserved')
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
        )"
);

$changedSlots = 0;
foreach ($eligibleSlots as $slot) {
    $pdo->beginTransaction();
    try {
        $releaseSlot->execute(['slot_id' => (int) $slot['slot_id']]);
        $changed = $releaseSlot->rowCount() === 1;
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    if ($changed) {
        $changedSlots++;
        fwrite(
            STDOUT,
            'Changed slot #' . (int) $slot['slot_id'] . ' '
                . (string) $slot['location_name'] . ' / '
                . (string) $slot['slot_number'] . ': '
                . (string) $slot['status'] . ' -> Available.' . PHP_EOL
        );
    }
}

$inconsistentRows = $pdo->query(
    "SELECT 'Reservation' AS entity, CAST(r.reservation_id AS CHAR) AS entity_id,
        'Checked-in reservation has no active session or completed paid session' AS issue
    FROM reservations AS r
    WHERE r.status = 'Checked-in'
        AND NOT EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            WHERE ps.reservation_id = r.reservation_id
                AND ps.status = 'Active'
                AND ps.exit_time IS NULL
        )
        AND NOT EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            INNER JOIN payments AS p ON p.session_id = ps.session_id
            WHERE ps.reservation_id = r.reservation_id
                AND ps.status = 'Completed'
                AND ps.exit_time IS NOT NULL
                AND p.payment_status = 'Paid'
        )
    UNION ALL
    SELECT 'Reservation', CAST(r.reservation_id AS CHAR),
        'Completed reservation still has an active session'
    FROM reservations AS r
    WHERE r.status = 'Completed'
        AND EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            WHERE ps.reservation_id = r.reservation_id
                AND ps.status = 'Active'
                AND ps.exit_time IS NULL
        )
    UNION ALL
    SELECT 'Reservation', CAST(r.reservation_id AS CHAR),
        'Completed paid session is linked to a reservation not marked Completed'
    FROM reservations AS r
    INNER JOIN parking_sessions AS ps ON ps.reservation_id = r.reservation_id
    WHERE r.status <> 'Completed'
        AND ps.status = 'Completed'
        AND ps.exit_time IS NOT NULL
        AND EXISTS (
            SELECT 1
            FROM payments AS p
            WHERE p.session_id = ps.session_id
                AND p.payment_status = 'Paid'
        )
    UNION ALL
    SELECT 'Session', CAST(ps.session_id AS CHAR),
        CONCAT('Active session uses slot #', ps.slot_id, ' with status ', s.status)
    FROM parking_sessions AS ps
    INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
    WHERE ps.status = 'Active'
        AND ps.exit_time IS NULL
        AND s.status <> 'Occupied'
    UNION ALL
    SELECT 'Slot', CAST(s.slot_id AS CHAR),
        CONCAT('Occupied slot ', s.slot_number, ' has an active reservation but no active session')
    FROM parking_slots AS s
    WHERE s.status = 'Occupied'
        AND NOT EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            WHERE ps.slot_id = s.slot_id
                AND ps.status = 'Active'
                AND ps.exit_time IS NULL
        )
        AND EXISTS (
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
        )
    UNION ALL
    SELECT 'Slot', CAST(s.slot_id AS CHAR),
        CONCAT('Reserved slot ', s.slot_number, ' has an active session')
    FROM parking_slots AS s
    WHERE s.status = 'Reserved'
        AND EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            WHERE ps.slot_id = s.slot_id
                AND ps.status = 'Active'
                AND ps.exit_time IS NULL
        )
    UNION ALL
    SELECT 'Slot', CAST(s.slot_id AS CHAR),
        CONCAT('Available slot ', s.slot_number, ' has an active session')
    FROM parking_slots AS s
    WHERE s.status = 'Available'
        AND EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            WHERE ps.slot_id = s.slot_id
                AND ps.status = 'Active'
                AND ps.exit_time IS NULL
        )
    ORDER BY entity, entity_id"
)->fetchAll();

fwrite(STDOUT, 'Reservations changed: ' . $changedReservations . PHP_EOL);
fwrite(STDOUT, 'Slots changed: ' . $changedSlots . PHP_EOL);
fwrite(STDOUT, 'Other inconsistent rows (not changed):' . PHP_EOL);
if ($inconsistentRows === []) {
    fwrite(STDOUT, "None found.\n");
} else {
    foreach ($inconsistentRows as $row) {
        fwrite(
            STDOUT,
            '- ' . (string) $row['entity'] . ' #' . (string) $row['entity_id']
                . ': ' . (string) $row['issue'] . PHP_EOL
        );
    }
}
