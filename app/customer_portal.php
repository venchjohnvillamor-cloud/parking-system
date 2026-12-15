<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'system_settings.php';

function customer_navigation_badges(PDO $pdo, int $customerId): array
{
    if ($customerId < 1) {
        throw new InvalidArgumentException('Customer ID must be positive.');
    }

    static $cache = [];
    if (array_key_exists($customerId, $cache)) {
        return $cache[$customerId];
    }

    $upcomingReservations = $pdo->prepare(
        "SELECT COUNT(*)
        FROM reservations
        WHERE user_id = :user_id
            AND status IN ('Pending', 'Confirmed')
            AND start_time >= CURRENT_TIMESTAMP"
    );
    $upcomingReservations->execute(['user_id' => $customerId]);

    $activeSession = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM parking_sessions AS ps
            INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
            WHERE v.user_id = :user_id
                AND ps.status = 'Active'
                AND ps.exit_time IS NULL
                AND ps.is_test_data = FALSE
        )"
    );
    $activeSession->execute(['user_id' => $customerId]);

    $cache[$customerId] = [
        'upcoming_reservations' => (int) $upcomingReservations->fetchColumn(),
        'has_active_session' => (bool) $activeSession->fetchColumn(),
    ];

    return $cache[$customerId];
}

function customer_availability_snapshot(PDO $pdo): array
{
    $settings = load_parkwise_system_settings($pdo);
    $earlyInterval = (string) $settings['reservation_early_arrival_minutes'];
    $graceInterval = (string) $settings['reservation_grace_minutes'];
    $statement = $pdo->prepare(
        "SELECT l.location_id, l.location_name, l.location_code, l.address,
            l.parking_type, l.status,
            l.opening_time, l.closing_time,
            (SELECT COUNT(*) FROM parking_slots AS capacity_slots
             WHERE capacity_slots.location_id = l.location_id) AS capacity_count,
            s.slot_id, s.slot_number, s.floor, s.slot_type, s.status,
            CASE
                WHEN s.slot_id IS NOT NULL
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
                            AND r.start_time - (:early_interval * INTERVAL '1 minute') <= CURRENT_TIMESTAMP
                            AND r.start_time + (:grace_interval * INTERVAL '1 minute') >= CURRENT_TIMESTAMP
                    )
                THEN 1
                ELSE 0
            END AS is_available
        FROM parking_locations AS l
        LEFT JOIN parking_slots AS s
            ON s.location_id = l.location_id AND s.status <> 'Maintenance'
        WHERE l.status = 'Active'
        ORDER BY l.location_name, l.location_id, s.slot_number, s.slot_id"
    );
    $statement->execute([
        'early_interval' => (int) $earlyInterval,
        'grace_interval' => (int) $graceInterval,
    ]);

    $locations = [];
    foreach ($statement->fetchAll() as $row) {
        $locationId = (int) $row['location_id'];
        if (!isset($locations[$locationId])) {
            $locations[$locationId] = [
                'location_id' => $locationId,
                'location_name' => (string) $row['location_name'],
                'location_code' => (string) $row['location_code'],
                'address' => (string) $row['address'],
                'parking_type' => (string) $row['parking_type'],
                'status' => (string) $row['status'],
                'opening_time' => (string) $row['opening_time'],
                'closing_time' => (string) $row['closing_time'],
                'capacity_count' => (int) $row['capacity_count'],
                'max_slots' => $settings['max_slots_per_location'],
                'available_count' => 0,
                'total_count' => 0,
                'slots' => [],
            ];
        }
        if ($row['slot_id'] === null) {
            continue;
        }

        $isAvailable = (int) $row['is_available'] === 1;
        $locations[$locationId]['total_count']++;
        if ($isAvailable) {
            $locations[$locationId]['available_count']++;
        }
        $locations[$locationId]['slots'][] = [
            'slot_id' => (int) $row['slot_id'],
            'slot_number' => (string) $row['slot_number'],
            'floor' => $row['floor'] !== null ? (string) $row['floor'] : null,
            'slot_type' => (string) $row['slot_type'],
            'status' => $isAvailable ? 'Available' : (string) $row['status'],
            'is_available' => $isAvailable,
        ];
    }

    return array_values($locations);
}
