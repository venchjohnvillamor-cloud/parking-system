<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$reservations = $pdo->query(
    "SELECT r.reservation_id, r.start_time,
        s.slot_number, s.floor, s.status AS slot_status,
        l.location_name
    FROM reservations AS r
    LEFT JOIN parking_slots AS s ON s.slot_id = r.slot_id
    LEFT JOIN parking_locations AS l ON l.location_id = s.location_id
    WHERE r.status = 'Checked-in'
        AND NOT EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            WHERE ps.reservation_id = r.reservation_id
                AND ps.status = 'Active'
                AND ps.exit_time IS NULL
        )
    ORDER BY r.reservation_id"
)->fetchAll();

if ($reservations === []) {
    fwrite(STDOUT, "No Checked-in reservations are missing an Active session." . PHP_EOL);
    exit(0);
}

fwrite(
    STDOUT,
    'Found ' . count($reservations)
        . ' Checked-in reservation(s) without an Active session. No rows were changed.'
        . PHP_EOL
);
foreach ($reservations as $reservation) {
    $slot = $reservation['slot_number'] === null
        ? 'missing slot'
        : (string) $reservation['slot_number']
            . ($reservation['floor'] !== null ? ' (floor ' . $reservation['floor'] . ')' : '');
    $location = $reservation['location_name'] ?? 'unknown location';
    $slotStatus = $reservation['slot_status'] ?? 'unknown';
    fwrite(
        STDOUT,
        'Reservation #' . (int) $reservation['reservation_id']
            . ' | ' . $location
            . ' | slot ' . $slot
            . ' | slot status: ' . $slotStatus
            . ' | start: ' . (string) $reservation['start_time']
            . PHP_EOL
            . 'Recommendation: verify the vehicle and session/payment history with an attendant, then reconcile the reservation and slot manually. Do not mark the slot Available until you confirm the vehicle has exited.'
            . PHP_EOL
    );
}
