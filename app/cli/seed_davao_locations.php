<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$locations = [
    [
        'name' => 'Davao Doctors Hospital Parking',
        'code' => 'DDH',
        'address' => 'Durban Alley, Poblacion District, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Hospital',
        'opening_time' => '00:00:00',
        'closing_time' => '23:59:59',
        'latitude' => 7.0700974,
        'longitude' => 125.6033999,
    ],
    [
        'name' => 'SM City Davao',
        'code' => 'SMD',
        'address' => 'Quimpo Boulevard, Ecoland, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '22:00:00',
        'latitude' => 7.0487529,
        'longitude' => 125.5888076,
    ],
    [
        'name' => 'Gaisano Mall of Davao',
        'code' => 'GMD',
        'address' => 'J. P. Laurel Avenue, Bajada, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '21:00:00',
        'latitude' => 7.0776251,
        'longitude' => 125.6141467,
    ],
    [
        'name' => 'Abreeza Mall',
        'code' => 'ABR',
        'address' => 'J. P. Laurel Avenue, Barangay 20-B, Poblacion District, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '22:00:00',
        'latitude' => 7.0912527,
        'longitude' => 125.6118884,
    ],
    [
        'name' => 'SM Lanang Premier',
        'code' => 'SML',
        'address' => 'J. P. Laurel Avenue, San Antonio, Davao City, Davao Region, 8000, Philippines',
        'type' => 'Shopping Center',
        'opening_time' => '10:00:00',
        'closing_time' => '22:00:00',
        'latitude' => 7.0989732,
        'longitude' => 125.6307653,
    ],
];

$find = $pdo->prepare(
    'SELECT location_id FROM parking_locations
    WHERE location_name = :location_name
    LIMIT 1'
);
$insert = $pdo->prepare(
    'INSERT INTO parking_locations (
        location_name, location_code, address, parking_type,
        opening_time, closing_time, latitude, longitude, status, is_sample_data
    ) VALUES (
        :location_name, :location_code, :address, :parking_type,
        :opening_time, :closing_time, :latitude, :longitude, \'Active\', 0
    )'
);

$created = 0;
$skipped = 0;
$pdo->beginTransaction();
try {
    foreach ($locations as $location) {
        $find->execute(['location_name' => $location['name']]);
        if ($find->fetchColumn() !== false) {
            $skipped++;
            continue;
        }

        $insert->execute([
            'location_name' => $location['name'],
            'location_code' => $location['code'],
            'address' => $location['address'],
            'parking_type' => $location['type'],
            'opening_time' => $location['opening_time'],
            'closing_time' => $location['closing_time'],
            'latitude' => $location['latitude'],
            'longitude' => $location['longitude'],
        ]);
        $created++;
    }

    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}

fwrite(STDOUT, sprintf(
    "Davao location seed complete: %d created, %d already present.\n",
    $created,
    $skipped
));
