<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'fees.php';

$existingTests = (int) $pdo->query(
    'SELECT
        (SELECT COUNT(*) FROM parking_sessions WHERE is_test_data = 1)
        + (SELECT COUNT(*) FROM payments WHERE is_test_data = 1)'
)->fetchColumn();
if ($existingTests > 0) {
    fwrite(STDERR, "Analytics test data already exists. The seeder will not add duplicates.\n");
    exit(1);
}

$vehiclesQuery = $pdo->prepare(
    'SELECT v.vehicle_id, v.vehicle_type, r.hourly_rate
    FROM vehicles AS v
    INNER JOIN parking_rates AS r
        ON r.vehicle_type = v.vehicle_type AND r.is_active = 1
    ORDER BY v.vehicle_id'
);
$vehiclesQuery->execute();
$vehicles = $vehiclesQuery->fetchAll();
if ($vehicles === []) {
    fwrite(STDERR, "Add at least one vehicle with an active hourly rate before seeding analytics data.\n");
    exit(1);
}

$slotsQuery = $pdo->prepare(
    "SELECT slot_id
    FROM parking_slots
    WHERE status <> 'Maintenance'
    ORDER BY slot_id"
);
$slotsQuery->execute();
$slotIds = array_map('intval', $slotsQuery->fetchAll(PDO::FETCH_COLUMN));
if ($slotIds === []) {
    fwrite(STDERR, "Add at least one non-maintenance parking slot before seeding analytics data.\n");
    exit(1);
}

$insertSession = $pdo->prepare(
    "INSERT INTO parking_sessions (
        vehicle_id, slot_id, entry_time, exit_time, total_fee, status, is_test_data
    ) VALUES (
        :vehicle_id, :slot_id, :entry_time, :exit_time, :total_fee, 'Completed', 1
    )"
);
$insertPayment = $pdo->prepare(
    "INSERT INTO payments (
        session_id, amount, amount_received, hourly_rate, payment_method,
        payment_status, is_test_data, created_at
    ) VALUES (
        :session_id, :amount, :amount_received, :hourly_rate, :payment_method,
        'Paid', 1, :created_at
    )"
);

$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);
$durations = [50, 95, 140, 200];
$inserted = 0;
$pdo->beginTransaction();
try {
    for ($daysAgo = 30; $daysAgo >= 1; $daysAgo--) {
        $day = $today->modify('-' . $daysAgo . ' days');
        $slotCursors = [];
        foreach ($slotIds as $slotId) {
            $slotCursors[$slotId] = $day->setTime(6, 0);
        }

        for ($index = 0; $index < 4; $index++) {
            $vehicle = $vehicles[($daysAgo * 4 + $index) % count($vehicles)];
            $slotId = $slotIds[($daysAgo * 4 + $index) % count($slotIds)];
            $entry = $slotCursors[$slotId];
            $exit = $entry->modify('+' . $durations[$index] . ' minutes');
            $slotCursors[$slotId] = $exit->modify('+15 minutes');
            $hourlyRate = (string) $vehicle['hourly_rate'];
            $vehicleType = (string) $vehicle['vehicle_type'];
            $feeCents = calculate_parking_fee(
                $entry->format('Y-m-d H:i:s'),
                $exit->format('Y-m-d H:i:s'),
                $vehicleType,
                [$vehicleType => $hourlyRate]
            );
            $amount = parking_cents_to_decimal($feeCents);

            $insertSession->execute([
                'vehicle_id' => (int) $vehicle['vehicle_id'],
                'slot_id' => $slotId,
                'entry_time' => $entry->format('Y-m-d H:i:s'),
                'exit_time' => $exit->format('Y-m-d H:i:s'),
                'total_fee' => $amount,
            ]);
            $sessionId = (int) $pdo->lastInsertId();
            $insertPayment->execute([
                'session_id' => $sessionId,
                'amount' => $amount,
                'amount_received' => $amount,
                'hourly_rate' => $hourlyRate,
                'payment_method' => $index % 2 === 0 ? 'Cash' : 'GCash',
                'created_at' => $exit->format('Y-m-d H:i:s'),
            ]);
            $inserted++;
        }
    }

    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}

fwrite(STDOUT, sprintf(
    "Inserted %d completed test sessions and matching paid test payments across 30 days.\n",
    $inserted
));
