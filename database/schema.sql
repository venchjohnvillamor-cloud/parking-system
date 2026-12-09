CREATE DATABASE IF NOT EXISTS parking_system
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE parking_system;

CREATE TABLE IF NOT EXISTS users (
    user_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    `password` VARCHAR(255) NOT NULL COMMENT 'Store password_hash() output only; never plaintext.',
    role ENUM('admin', 'attendant', 'customer') NOT NULL DEFAULT 'customer',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role (role)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vehicles (
    vehicle_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    plate_number VARCHAR(20) NOT NULL,
    vehicle_type ENUM('Motorcycle', 'Car', 'SUV/Van') NOT NULL,
    model VARCHAR(100) NULL,
    color VARCHAR(50) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (vehicle_id),
    UNIQUE KEY uq_vehicles_plate_number (plate_number),
    KEY idx_vehicles_user (user_id),
    KEY idx_vehicles_type (vehicle_type),
    CONSTRAINT fk_vehicles_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS parking_locations (
    location_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    location_name VARCHAR(150) NOT NULL,
    address VARCHAR(255) NOT NULL,
    latitude DECIMAL(10, 7) NULL,
    longitude DECIMAL(10, 7) NULL,
    image_path VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (location_id),
    KEY idx_parking_locations_name (location_name),
    CONSTRAINT chk_parking_locations_coordinates CHECK (
        (latitude IS NULL AND longitude IS NULL)
        OR (
            latitude IS NOT NULL AND longitude IS NOT NULL
            AND latitude BETWEEN -90 AND 90
            AND longitude BETWEEN -180 AND 180
        )
    )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS parking_slots (
    slot_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    location_id BIGINT UNSIGNED NOT NULL,
    slot_number VARCHAR(32) NOT NULL,
    slot_type ENUM('Regular', 'Motorcycle', 'PWD') NOT NULL DEFAULT 'Regular',
    status ENUM('Available', 'Occupied', 'Reserved', 'Maintenance') NOT NULL DEFAULT 'Available',
    pos_x DECIMAL(5, 2) NULL COMMENT 'Center X coordinate as a percentage of the lot image.',
    pos_y DECIMAL(5, 2) NULL COMMENT 'Center Y coordinate as a percentage of the lot image.',
    `width` DECIMAL(5, 2) NULL COMMENT 'Slot width as a percentage of the lot image.',
    `height` DECIMAL(5, 2) NULL COMMENT 'Slot height as a percentage of the lot image.',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (slot_id),
    UNIQUE KEY uq_parking_slots_location_number (location_id, slot_number),
    KEY idx_parking_slots_location_status (location_id, status),
    KEY idx_parking_slots_location_type (location_id, slot_type),
    CONSTRAINT fk_parking_slots_location
        FOREIGN KEY (location_id) REFERENCES parking_locations (location_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_parking_slots_image_position CHECK (
        (pos_x IS NULL AND pos_y IS NULL AND `width` IS NULL AND `height` IS NULL)
        OR (
            pos_x IS NOT NULL AND pos_y IS NOT NULL
            AND `width` IS NOT NULL AND `height` IS NOT NULL
            AND pos_x BETWEEN 0 AND 100 AND pos_y BETWEEN 0 AND 100
            AND `width` > 0 AND `width` <= 100
            AND `height` > 0 AND `height` <= 100
            AND pos_x >= `width` / 2 AND pos_x <= 100 - `width` / 2
            AND pos_y >= `height` / 2 AND pos_y <= 100 - `height` / 2
        )
    )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS parking_rates (
    rate_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_type ENUM('Motorcycle', 'Car', 'SUV/Van') NOT NULL,
    hourly_rate DECIMAL(10, 2) NOT NULL,
    is_sample TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rate_id),
    UNIQUE KEY uq_parking_rates_vehicle_type (vehicle_type),
    CONSTRAINT chk_parking_rates_hourly_rate CHECK (hourly_rate > 0)
) ENGINE=InnoDB;

-- Reservation overlap must be checked in the booking transaction: lock the
-- selected parking_slots row, then reject overlapping Pending, Confirmed, or
-- Checked-in intervals before inserting or changing a reservation.
CREATE TABLE IF NOT EXISTS reservations (
    reservation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    slot_id BIGINT UNSIGNED NOT NULL,
    start_time DATETIME NOT NULL,
    end_time DATETIME NOT NULL,
    status ENUM('Pending', 'Confirmed', 'Checked-in', 'Cancelled', 'Expired')
        NOT NULL DEFAULT 'Pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (reservation_id),
    KEY idx_reservations_user_start (user_id, start_time),
    KEY idx_reservations_vehicle_start (vehicle_id, start_time),
    KEY idx_reservations_slot_interval_status (slot_id, start_time, end_time, status),
    CONSTRAINT fk_reservations_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_reservations_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES vehicles (vehicle_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_reservations_slot
        FOREIGN KEY (slot_id) REFERENCES parking_slots (slot_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_reservations_time CHECK (end_time > start_time)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS parking_sessions (
    session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    slot_id BIGINT UNSIGNED NOT NULL,
    attendant_id BIGINT UNSIGNED NULL,
    reservation_id BIGINT UNSIGNED NULL,
    entry_time DATETIME NOT NULL,
    exit_time DATETIME NULL,
    total_fee DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    status ENUM('Active', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Active',
    active_slot_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE WHEN status = 'Active' AND exit_time IS NULL THEN slot_id ELSE NULL END
        ) STORED,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (session_id),
    UNIQUE KEY uq_parking_sessions_one_active_slot (active_slot_id),
    UNIQUE KEY uq_parking_sessions_reservation (reservation_id),
    KEY idx_parking_sessions_vehicle_entry (vehicle_id, entry_time),
    KEY idx_parking_sessions_slot_status (slot_id, status),
    KEY idx_parking_sessions_attendant_entry (attendant_id, entry_time),
    CONSTRAINT fk_parking_sessions_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES vehicles (vehicle_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_parking_sessions_slot
        FOREIGN KEY (slot_id) REFERENCES parking_slots (slot_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_parking_sessions_attendant
        FOREIGN KEY (attendant_id) REFERENCES users (user_id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_parking_sessions_reservation
        FOREIGN KEY (reservation_id) REFERENCES reservations (reservation_id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT chk_parking_sessions_fee CHECK (total_fee >= 0),
    CONSTRAINT chk_parking_sessions_times CHECK (
        (status <> 'Active' OR exit_time IS NULL)
        AND (status <> 'Completed' OR exit_time IS NOT NULL)
        AND (exit_time IS NULL OR exit_time >= entry_time)
    )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qr_codes (
    qr_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    reservation_id BIGINT UNSIGNED NULL,
    session_id BIGINT UNSIGNED NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    is_used TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('Active', 'Used', 'Expired', 'Revoked') NOT NULL DEFAULT 'Active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (qr_id),
    UNIQUE KEY uq_qr_codes_token_hash (token_hash),
    KEY idx_qr_codes_vehicle_status_expiry (vehicle_id, status, expires_at),
    KEY idx_qr_codes_reservation (reservation_id),
    KEY idx_qr_codes_session (session_id),
    CONSTRAINT fk_qr_codes_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES vehicles (vehicle_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_qr_codes_reservation
        FOREIGN KEY (reservation_id) REFERENCES reservations (reservation_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_qr_codes_session
        FOREIGN KEY (session_id) REFERENCES parking_sessions (session_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_qr_codes_reference CHECK (
        reservation_id IS NOT NULL OR session_id IS NOT NULL
    ),
    CONSTRAINT chk_qr_codes_used CHECK (
        (is_used = 0 AND used_at IS NULL)
        OR (is_used = 1 AND used_at IS NOT NULL)
    )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payments (
    payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    payment_method ENUM('Cash', 'GCash', 'Card', 'Other') NOT NULL,
    payment_status ENUM('Pending', 'Paid', 'Failed', 'Refunded') NOT NULL DEFAULT 'Pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (payment_id),
    KEY idx_payments_session_created (session_id, created_at),
    KEY idx_payments_status_created (payment_status, created_at),
    CONSTRAINT fk_payments_session
        FOREIGN KEY (session_id) REFERENCES parking_sessions (session_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_payments_amount CHECK (amount >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_logs (
    log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (log_id),
    KEY idx_activity_logs_user_created (user_id, created_at),
    KEY idx_activity_logs_created (created_at),
    CONSTRAINT fk_activity_logs_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS system_settings (
    setting_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    setting_name VARCHAR(100) NOT NULL,
    setting_value TEXT NULL,
    PRIMARY KEY (setting_id),
    UNIQUE KEY uq_system_settings_name (setting_name)
) ENGINE=InnoDB;

INSERT IGNORE INTO parking_locations (
    location_id, location_name, address, latitude, longitude, image_path
) VALUES (
    1, 'Sample Parking Location', 'Replace with the real address before use', NULL, NULL, NULL
);

INSERT IGNORE INTO parking_slots (location_id, slot_number, slot_type, status) VALUES
    (1, 'R-01', 'Regular', 'Available'),
    (1, 'R-02', 'Regular', 'Available'),
    (1, 'R-03', 'Regular', 'Available'),
    (1, 'R-04', 'Regular', 'Available'),
    (1, 'R-05', 'Regular', 'Available'),
    (1, 'R-06', 'Regular', 'Available'),
    (1, 'R-07', 'Regular', 'Available'),
    (1, 'R-08', 'Regular', 'Available'),
    (1, 'R-09', 'Regular', 'Available'),
    (1, 'R-10', 'Regular', 'Available'),
    (1, 'R-11', 'Regular', 'Available'),
    (1, 'R-12', 'Regular', 'Available'),
    (1, 'M-01', 'Motorcycle', 'Available'),
    (1, 'M-02', 'Motorcycle', 'Available'),
    (1, 'M-03', 'Motorcycle', 'Available'),
    (1, 'M-04', 'Motorcycle', 'Available'),
    (1, 'M-05', 'Motorcycle', 'Available'),
    (1, 'M-06', 'Motorcycle', 'Available'),
    (1, 'P-01', 'PWD', 'Available'),
    (1, 'P-02', 'PWD', 'Available');

INSERT IGNORE INTO parking_rates (vehicle_type, hourly_rate, is_sample) VALUES
    ('Motorcycle', 20.00, 1),
    ('Car', 40.00, 1),
    ('SUV/Van', 50.00, 1);
