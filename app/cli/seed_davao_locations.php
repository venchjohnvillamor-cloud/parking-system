<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'system_settings.php';

$slotLimit = load_parkwise_system_settings($pdo)['max_slots_per_location'];
$targetSlotCount = min(20, $slotLimit);
$locations = [
    [
        'name' => 'Davao Doctors Hospital Parking',
        'code' => 'DDH',
        'address' => 'Durban Alley, Poblacion District, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Hospital',
        'opening_time' => '00:00:00',
        'closing_time' => '23:59:59',
    ],
    [
        'name' => 'SM City Davao',
        'code' => 'SMD',
        'address' => 'Quimpo Boulevard, Ecoland, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '22:00:00',
    ],
    [
        'name' => 'Gaisano Mall of Davao',
        'code' => 'GMD',
        'address' => 'J. P. Laurel Avenue, Bajada, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '21:00:00',
    ],
    [
        'name' => 'Abreeza Mall',
        'code' => 'ABR',
        'address' => 'J. P. Laurel Avenue, Barangay 20-B, Poblacion District, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '22:00:00',
    ],
    [
        'name' => 'SM Lanang Premier',
        'code' => 'SML',
        'address' => 'J. P. Laurel Avenue, San Antonio, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '22:00:00',
    ],
];

$find = $pdo->prepare(
    'SELECT location_id FROM parking_locations
    WHERE location_name = :location_name
    LIMIT 1
    FOR UPDATE'
);
$insert = $pdo->prepare(
    'INSERT INTO parking_locations (
        location_name, location_code, address, parking_type,
        opening_time, closing_time, status, is_sample_data
    ) VALUES (
        :location_name, :location_code, :address, :parking_type,
        :opening_time, :closing_time, \'Active\', 0
    )'
);
$findSlots = $pdo->prepare(
    'SELECT slot_number FROM parking_slots WHERE location_id = :location_id'
);
$insertSlot = $pdo->prepare(
    "INSERT INTO parking_slots (location_id, slot_number, slot_type, status)
    VALUES (:location_id, :slot_number, 'Regular', 'Available')"
);

$created = 0;
$skipped = 0;
$slotsCreated = 0;
$pdo->beginTransaction();
try {
    foreach ($locations as $location) {
        $find->execute(['location_name' => $location['name']]);
        $locationId = $find->fetchColumn();
        if ($locationId === false) {
            $insert->execute([
                'location_name' => $location['name'],
                'location_code' => $location['code'],
                'address' => $location['address'],
                'parking_type' => $location['type'],
                'opening_time' => $location['opening_time'],
                'closing_time' => $location['closing_time'],
            ]);
            $locationId = (int) $pdo->lastInsertId();
            $created++;
        } else {
            $skipped++;
        }

        $findSlots->execute(['location_id' => (int) $locationId]);
        $existingNumbers = array_fill_keys(
            array_map('strtoupper', $findSlots->fetchAll(PDO::FETCH_COLUMN)),
            true
        );
        $slotCount = count($existingNumbers);
        for ($number = 1; $number <= 20 && $slotCount < $targetSlotCount; $number++) {
            $slotNumber = 'C-' . str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            if (isset($existingNumbers[$slotNumber])) {
                continue;
            }
            $insertSlot->execute([
                'location_id' => (int) $locationId,
                'slot_number' => $slotNumber,
            ]);
            $existingNumbers[$slotNumber] = true;
            $slotCount++;
            $slotsCreated++;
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
    "Davao location seed complete: %d locations created, %d already present; %d slots added.\n",
    $created,
    $skipped,
    $slotsCreated
));
