-- Apply once to an existing ParkEase database. Back up the database first.
-- Existing locations are preserved and assigned generated unique location codes.
USE parking_system;

ALTER TABLE parking_locations
    ADD COLUMN location_code VARCHAR(20) NULL AFTER location_name,
    ADD COLUMN parking_type ENUM(
        'Open Lot',
        'Shopping Center',
        'Street',
        'Multi-Level Building',
        'Hospital'
    ) NOT NULL DEFAULT 'Open Lot' AFTER address,
    ADD COLUMN opening_time TIME NOT NULL DEFAULT '00:00:00' AFTER parking_type,
    ADD COLUMN closing_time TIME NOT NULL DEFAULT '23:59:59' AFTER opening_time,
    ADD COLUMN status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active' AFTER closing_time,
    ADD COLUMN is_sample_data TINYINT(1) NOT NULL DEFAULT 0 AFTER status;

UPDATE parking_locations
SET location_code = CONCAT('L', UPPER(HEX(location_id)))
WHERE location_code IS NULL;

ALTER TABLE parking_locations
    MODIFY COLUMN location_code VARCHAR(20) NOT NULL,
    ADD UNIQUE KEY uq_parking_locations_code (location_code),
    ADD KEY idx_parking_locations_status_name (status, location_name);

ALTER TABLE parking_slots
    ADD COLUMN floor VARCHAR(20) NULL AFTER slot_number;

INSERT IGNORE INTO parking_locations (
    location_name, location_code, address, parking_type,
    opening_time, closing_time, status, is_sample_data
) VALUES
    (
        'City Public Parking', 'CPP', 'City Center, Davao City, Davao Region, Philippines',
        'Open Lot', '06:00:00', '22:00:00', 'Active', 1
    ),
    (
        'Commercial Area Parking', 'CAP', 'Commercial District, Davao City, Davao Region, Philippines',
        'Shopping Center', '10:00:00', '22:00:00', 'Active', 1
    ),
    (
        'Central Parking Building', 'CPB', 'Poblacion District, Davao City, Davao Region, Philippines',
        'Multi-Level Building', '06:00:00', '23:00:00', 'Active', 1
    );

INSERT IGNORE INTO parking_slots (location_id, slot_number, floor, slot_type, status)
SELECT
    l.location_id,
    CASE
        WHEN slot_numbers.slot_index <= slot_plan.regular_slots
            THEN CONCAT('C-', LPAD(slot_numbers.slot_index, 2, '0'))
        WHEN slot_numbers.slot_index <= slot_plan.regular_slots + slot_plan.motorcycle_slots
            THEN CONCAT('M-', LPAD(slot_numbers.slot_index - slot_plan.regular_slots, 2, '0'))
        ELSE CONCAT(
            'P-',
            LPAD(slot_numbers.slot_index - slot_plan.regular_slots - slot_plan.motorcycle_slots, 2, '0')
        )
    END,
    CASE
        WHEN slot_plan.floor_count = 0 THEN NULL
        WHEN slot_numbers.slot_index <= CEIL(slot_plan.total_slots / slot_plan.floor_count) THEN 'Level 1'
        WHEN slot_numbers.slot_index <= CEIL(2 * slot_plan.total_slots / slot_plan.floor_count) THEN 'Level 2'
        ELSE 'Level 3'
    END,
    CASE
        WHEN slot_numbers.slot_index <= slot_plan.regular_slots THEN 'Regular'
        WHEN slot_numbers.slot_index <= slot_plan.regular_slots + slot_plan.motorcycle_slots THEN 'Motorcycle'
        ELSE 'PWD'
    END,
    'Available'
FROM parking_locations AS l
INNER JOIN (
    SELECT 'CPP' AS location_code, 20 AS total_slots, 12 AS regular_slots, 7 AS motorcycle_slots, 0 AS floor_count
    UNION ALL
    SELECT 'CAP', 20, 15, 4, 0
    UNION ALL
    SELECT 'CPB', 20, 18, 1, 3
) AS slot_plan ON slot_plan.location_code = l.location_code
CROSS JOIN (
    SELECT ones.n + 10 * tens.n + 100 * hundreds.n + 1 AS slot_index
    FROM (
        SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS ones
    CROSS JOIN (
        SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS tens
    CROSS JOIN (
        SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS hundreds
) AS slot_numbers
WHERE l.is_sample_data = 1
    AND slot_numbers.slot_index <= slot_plan.total_slots;
