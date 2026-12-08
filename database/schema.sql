CREATE DATABASE IF NOT EXISTS parking_system
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE parking_system;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('driver', 'guard', 'admin') NOT NULL DEFAULT 'driver',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_active (role, is_active)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS parking_slots (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slot_code VARCHAR(32) NOT NULL,
    zone VARCHAR(80) NULL,
    status ENUM('available', 'reserved', 'occupied') NOT NULL DEFAULT 'available',
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_parking_slots_code (slot_code),
    KEY idx_parking_slots_status_enabled (status, is_enabled)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS parking_rates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    first_period_hours SMALLINT UNSIGNED NOT NULL DEFAULT 3,
    first_period_amount DECIMAL(10, 2) NOT NULL DEFAULT 30.00,
    additional_hour_amount DECIMAL(10, 2) NOT NULL DEFAULT 10.00,
    effective_from DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_parking_rates_active_effective (is_active, effective_from),
    CONSTRAINT fk_parking_rates_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE SET NULL,
    CONSTRAINT chk_parking_rates_first_hours
        CHECK (first_period_hours > 0),
    CONSTRAINT chk_parking_rates_amounts
        CHECK (first_period_amount >= 0 AND additional_hour_amount >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bookings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slot_id BIGINT UNSIGNED NOT NULL,
    driver_id BIGINT UNSIGNED NULL,
    plate_number VARCHAR(20) NOT NULL,
    booking_type ENUM('reservation', 'walk_in') NOT NULL DEFAULT 'reservation',
    status ENUM('reserved', 'occupied', 'completed', 'expired', 'cancelled')
        NOT NULL DEFAULT 'reserved',
    booking_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    scheduled_at DATETIME NULL,
    expires_at DATETIME NULL,
    checked_in_at DATETIME NULL,
    checked_out_at DATETIME NULL,
    amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    payment_method ENUM('cash', 'gcash_demo') NULL,
    payment_status ENUM('unpaid', 'paid') NOT NULL DEFAULT 'unpaid',
    paid_at DATETIME NULL,
    qr_token CHAR(64) NULL,
    checked_in_by BIGINT UNSIGNED NULL,
    checked_out_by BIGINT UNSIGNED NULL,
    paid_confirmed_by BIGINT UNSIGNED NULL,
    active_slot_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE
                WHEN status IN ('reserved', 'occupied') THEN slot_id
                ELSE NULL
            END
        ) STORED,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bookings_active_slot (active_slot_id),
    UNIQUE KEY uq_bookings_qr_token (qr_token),
    KEY idx_bookings_driver_time (driver_id, booking_time),
    KEY idx_bookings_status_scheduled (status, scheduled_at),
    KEY idx_bookings_type_time (booking_type, booking_time),
    KEY idx_bookings_payment_time (payment_status, paid_at),
    KEY idx_bookings_check_in (checked_in_at),
    CONSTRAINT fk_bookings_slot
        FOREIGN KEY (slot_id) REFERENCES parking_slots (id),
    CONSTRAINT fk_bookings_driver
        FOREIGN KEY (driver_id) REFERENCES users (id)
        ON DELETE SET NULL,
    CONSTRAINT fk_bookings_checked_in_by
        FOREIGN KEY (checked_in_by) REFERENCES users (id)
        ON DELETE SET NULL,
    CONSTRAINT fk_bookings_checked_out_by
        FOREIGN KEY (checked_out_by) REFERENCES users (id)
        ON DELETE SET NULL,
    CONSTRAINT fk_bookings_paid_confirmed_by
        FOREIGN KEY (paid_confirmed_by) REFERENCES users (id)
        ON DELETE SET NULL,
    CONSTRAINT chk_bookings_amount CHECK (amount >= 0),
    CONSTRAINT chk_bookings_schedule
        CHECK (booking_type <> 'reservation' OR scheduled_at IS NOT NULL),
    CONSTRAINT chk_bookings_check_in_out
        CHECK (checked_out_at IS NULL OR checked_in_at IS NOT NULL),
    CONSTRAINT chk_bookings_paid_timestamp
        CHECK (
            payment_status <> 'paid'
            OR (paid_at IS NOT NULL AND payment_method IS NOT NULL)
        )
) ENGINE=InnoDB;

INSERT INTO parking_rates (
    first_period_hours,
    first_period_amount,
    additional_hour_amount,
    effective_from,
    is_active
)
SELECT 3, 30.00, 10.00, CURRENT_TIMESTAMP, 1
WHERE NOT EXISTS (SELECT 1 FROM parking_rates);
