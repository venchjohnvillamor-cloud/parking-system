<?php

declare(strict_types=1);

function customer_availability_snapshot(PDO $pdo): array
{
    $statement = $pdo->prepare(
        "SELECT l.location_id, l.location_name, l.address, l.parking_type,
            l.opening_time, l.closing_time,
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
                            AND r.status IN ('Pending', 'Confirmed', 'Checked-in')
                            AND r.start_time <= CURRENT_TIMESTAMP
                            AND r.end_time > CURRENT_TIMESTAMP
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
    $statement->execute();

    $locations = [];
    foreach ($statement->fetchAll() as $row) {
        $locationId = (int) $row['location_id'];
        if (!isset($locations[$locationId])) {
            $locations[$locationId] = [
                'location_id' => $locationId,
                'location_name' => (string) $row['location_name'],
                'address' => (string) $row['address'],
                'parking_type' => (string) $row['parking_type'],
                'opening_time' => (string) $row['opening_time'],
                'closing_time' => (string) $row['closing_time'],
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
