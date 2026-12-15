-- ParkEase PostgreSQL/Supabase schema

CREATE TABLE IF NOT EXISTS users (
    user_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password VARCHAR(255) NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'customer'
        CHECK (role IN ('admin', 'attendant', 'customer')),
    must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email ON users (email);
CREATE INDEX IF NOT EXISTS idx_users_role ON users (role);

CREATE TABLE IF NOT EXISTS vehicles (
    vehicle_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users (user_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    plate_number VARCHAR(20) NOT NULL,
    vehicle_type VARCHAR(20) NOT NULL
        CHECK (vehicle_type IN ('Motorcycle', 'Car', 'SUV/Van')),
    model VARCHAR(100),
    color VARCHAR(50),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_vehicles_plate_number ON vehicles (plate_number);
CREATE INDEX IF NOT EXISTS idx_vehicles_user ON vehicles (user_id);
CREATE INDEX IF NOT EXISTS idx_vehicles_type ON vehicles (vehicle_type);

CREATE TABLE IF NOT EXISTS parking_locations (
    location_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    location_name VARCHAR(150) NOT NULL,
    location_code VARCHAR(20) NOT NULL,
    address VARCHAR(255) NOT NULL,
    parking_type VARCHAR(30) NOT NULL DEFAULT 'Open Lot'
        CHECK (parking_type IN ('Open Lot', 'Shopping Center', 'Street', 'Multi-Level Building', 'Hospital')),
    opening_time TIME NOT NULL,
    closing_time TIME NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Active'
        CHECK (status IN ('Active', 'Inactive')),
    is_sample_data BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_parking_locations_code ON parking_locations (location_code);
CREATE INDEX IF NOT EXISTS idx_parking_locations_name ON parking_locations (location_name);
CREATE INDEX IF NOT EXISTS idx_parking_locations_status_name ON parking_locations (status, location_name);

CREATE TABLE IF NOT EXISTS parking_slots (
    slot_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    location_id BIGINT NOT NULL REFERENCES parking_locations (location_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    slot_number VARCHAR(32) NOT NULL,
    floor VARCHAR(20),
    slot_type VARCHAR(20) NOT NULL DEFAULT 'Regular'
        CHECK (slot_type IN ('Regular', 'Motorcycle', 'PWD')),
    status VARCHAR(20) NOT NULL DEFAULT 'Available'
        CHECK (status IN ('Available', 'Occupied', 'Reserved', 'Maintenance')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_parking_slots_location_number ON parking_slots (location_id, slot_number);
CREATE INDEX IF NOT EXISTS idx_parking_slots_location_status ON parking_slots (location_id, status);
CREATE INDEX IF NOT EXISTS idx_parking_slots_location_type ON parking_slots (location_id, slot_type);

CREATE TABLE IF NOT EXISTS parking_rates (
    rate_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    vehicle_type VARCHAR(20) NOT NULL
        CHECK (vehicle_type IN ('Motorcycle', 'Car', 'SUV/Van')),
    hourly_rate NUMERIC(10, 2) NOT NULL CHECK (hourly_rate > 0),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    is_sample BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_parking_rates_active_vehicle_type
    ON parking_rates (vehicle_type) WHERE is_active;

CREATE TABLE IF NOT EXISTS reservations (
    reservation_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users (user_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    vehicle_id BIGINT NOT NULL REFERENCES vehicles (vehicle_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    slot_id BIGINT NOT NULL REFERENCES parking_slots (slot_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    start_time TIMESTAMPTZ NOT NULL,
    end_time TIMESTAMPTZ NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending'
        CHECK (status IN ('Pending', 'Confirmed', 'Checked-in', 'Completed', 'Cancelled', 'Expired')),
    cancellation_reason VARCHAR(500),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_reservations_time CHECK (end_time > start_time)
);
CREATE INDEX IF NOT EXISTS idx_reservations_user_start ON reservations (user_id, start_time);
CREATE INDEX IF NOT EXISTS idx_reservations_vehicle_start ON reservations (vehicle_id, start_time);
CREATE INDEX IF NOT EXISTS idx_reservations_slot_status_interval ON reservations (slot_id, status, start_time, end_time);

CREATE TABLE IF NOT EXISTS parking_sessions (
    session_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    vehicle_id BIGINT NOT NULL REFERENCES vehicles (vehicle_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    slot_id BIGINT NOT NULL REFERENCES parking_slots (slot_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    attendant_id BIGINT REFERENCES users (user_id) ON DELETE SET NULL ON UPDATE CASCADE,
    reservation_id BIGINT REFERENCES reservations (reservation_id) ON DELETE SET NULL ON UPDATE CASCADE,
    entry_time TIMESTAMPTZ NOT NULL,
    exit_time TIMESTAMPTZ,
    total_fee NUMERIC(10, 2) NOT NULL DEFAULT 0.00 CHECK (total_fee >= 0),
    status VARCHAR(20) NOT NULL DEFAULT 'Active'
        CHECK (status IN ('Active', 'Completed', 'Cancelled')),
    is_test_data BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_parking_sessions_times CHECK (
        (status <> 'Active' OR exit_time IS NULL)
        AND (status <> 'Completed' OR exit_time IS NOT NULL)
        AND (exit_time IS NULL OR exit_time >= entry_time)
    )
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_parking_sessions_one_active_slot
    ON parking_sessions (slot_id) WHERE status = 'Active' AND exit_time IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_parking_sessions_reservation
    ON parking_sessions (reservation_id) WHERE reservation_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_parking_sessions_vehicle_entry ON parking_sessions (vehicle_id, entry_time);
CREATE INDEX IF NOT EXISTS idx_parking_sessions_slot_status ON parking_sessions (slot_id, status);
CREATE INDEX IF NOT EXISTS idx_parking_sessions_attendant_entry ON parking_sessions (attendant_id, entry_time);
CREATE INDEX IF NOT EXISTS idx_parking_sessions_test_entry ON parking_sessions (is_test_data, entry_time);

CREATE TABLE IF NOT EXISTS qr_codes (
    qr_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    vehicle_id BIGINT NOT NULL REFERENCES vehicles (vehicle_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    token_type VARCHAR(20) NOT NULL CHECK (token_type IN ('Vehicle', 'Reservation', 'Session')),
    reservation_id BIGINT REFERENCES reservations (reservation_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    session_id BIGINT REFERENCES parking_sessions (session_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    token_hash CHAR(64) NOT NULL,
    token_version INTEGER NOT NULL DEFAULT 1,
    expires_at TIMESTAMPTZ,
    is_single_use BOOLEAN NOT NULL DEFAULT TRUE,
    used_at TIMESTAMPTZ,
    is_used BOOLEAN NOT NULL DEFAULT FALSE,
    status VARCHAR(20) NOT NULL DEFAULT 'Active'
        CHECK (status IN ('Active', 'Used', 'Expired', 'Revoked')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_qr_codes_reference CHECK (
        (token_type = 'Vehicle'
            AND reservation_id IS NULL AND session_id IS NULL
            AND expires_at IS NULL AND is_single_use = FALSE
            AND is_used = FALSE AND used_at IS NULL)
        OR (token_type = 'Reservation' AND reservation_id IS NOT NULL AND expires_at IS NOT NULL)
        OR (token_type = 'Session' AND session_id IS NOT NULL AND expires_at IS NOT NULL)
    ),
    CONSTRAINT chk_qr_codes_used CHECK (
        (is_used = FALSE AND used_at IS NULL)
        OR (is_used = TRUE AND used_at IS NOT NULL)
    )
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_qr_codes_token_hash ON qr_codes (token_hash);
CREATE UNIQUE INDEX IF NOT EXISTS uq_qr_codes_active_vehicle
    ON qr_codes (vehicle_id) WHERE token_type = 'Vehicle' AND status = 'Active';
CREATE INDEX IF NOT EXISTS idx_qr_codes_vehicle_status_expiry ON qr_codes (vehicle_id, status, expires_at);
CREATE INDEX IF NOT EXISTS idx_qr_codes_vehicle_type_status ON qr_codes (vehicle_id, token_type, status);
CREATE INDEX IF NOT EXISTS idx_qr_codes_reservation ON qr_codes (reservation_id);
CREATE INDEX IF NOT EXISTS idx_qr_codes_session ON qr_codes (session_id);

CREATE TABLE IF NOT EXISTS payments (
    payment_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    session_id BIGINT NOT NULL REFERENCES parking_sessions (session_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    amount NUMERIC(10, 2) NOT NULL CHECK (amount >= 0),
    amount_received NUMERIC(10, 2) NOT NULL,
    hourly_rate NUMERIC(10, 2) CHECK (hourly_rate IS NULL OR hourly_rate > 0),
    attendant_id BIGINT REFERENCES users (user_id) ON DELETE SET NULL ON UPDATE CASCADE,
    payment_method VARCHAR(20) NOT NULL
        CHECK (payment_method IN ('Cash', 'GCash', 'Card', 'Other')),
    payment_status VARCHAR(20) NOT NULL DEFAULT 'Pending'
        CHECK (payment_status IN ('Pending', 'Paid', 'Failed', 'Refunded')),
    is_test_data BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_payments_amount_received CHECK (amount_received >= amount)
);
CREATE INDEX IF NOT EXISTS idx_payments_session_created ON payments (session_id, created_at);
CREATE INDEX IF NOT EXISTS idx_payments_status_created ON payments (payment_status, created_at);
CREATE INDEX IF NOT EXISTS idx_payments_attendant_created ON payments (attendant_id, created_at);
CREATE INDEX IF NOT EXISTS idx_payments_test_created_status ON payments (is_test_data, created_at, payment_status);

CREATE TABLE IF NOT EXISTS activity_logs (
    log_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id BIGINT REFERENCES users (user_id) ON DELETE SET NULL ON UPDATE CASCADE,
    action VARCHAR(255) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_activity_logs_user_created ON activity_logs (user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_activity_logs_created ON activity_logs (created_at);

CREATE TABLE IF NOT EXISTS system_settings (
    setting_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    setting_name VARCHAR(100) NOT NULL,
    setting_value TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_system_settings_name ON system_settings (setting_name);

INSERT INTO parking_locations (
    location_name, location_code, address, parking_type,
    opening_time, closing_time, status, is_sample_data
) VALUES
    ('City Public Parking', 'CPP', 'City Center, Davao City, Davao Region, Philippines', 'Open Lot', '06:00:00', '22:00:00', 'Active', TRUE),
    ('Commercial Area Parking', 'CAP', 'Commercial District, Davao City, Davao Region, Philippines', 'Shopping Center', '10:00:00', '22:00:00', 'Active', TRUE),
    ('Central Parking Building', 'CPB', 'Poblacion District, Davao City, Davao Region, Philippines', 'Multi-Level Building', '06:00:00', '23:00:00', 'Active', TRUE)
ON CONFLICT (location_code) DO NOTHING;

WITH slot_plan(location_code, total_slots, regular_slots, motorcycle_slots, floor_count) AS (
    VALUES
        ('CPP', 20, 12, 7, 0),
        ('CAP', 20, 15, 4, 0),
        ('CPB', 20, 18, 1, 3)
),
slot_numbers AS (
    SELECT generate_series(1, 20) AS slot_index
),
generated_slots AS (
    SELECT
        l.location_id,
        CASE
            WHEN sn.slot_index <= sp.regular_slots
                THEN 'C-' || LPAD(sn.slot_index::TEXT, 2, '0')
            WHEN sn.slot_index <= sp.regular_slots + sp.motorcycle_slots
                THEN 'M-' || LPAD((sn.slot_index - sp.regular_slots)::TEXT, 2, '0')
            ELSE 'P-' || LPAD((sn.slot_index - sp.regular_slots - sp.motorcycle_slots)::TEXT, 2, '0')
        END AS slot_number,
        CASE
            WHEN sp.floor_count = 0 THEN NULL
            WHEN sn.slot_index <= CEIL(sp.total_slots::NUMERIC / sp.floor_count) THEN 'Level 1'
            WHEN sn.slot_index <= CEIL(2 * sp.total_slots::NUMERIC / sp.floor_count) THEN 'Level 2'
            ELSE 'Level 3'
        END AS floor,
        CASE
            WHEN sn.slot_index <= sp.regular_slots THEN 'Regular'
            WHEN sn.slot_index <= sp.regular_slots + sp.motorcycle_slots THEN 'Motorcycle'
            ELSE 'PWD'
        END AS slot_type
    FROM parking_locations l
    JOIN slot_plan sp ON sp.location_code = l.location_code
    JOIN slot_numbers sn ON sn.slot_index <= sp.total_slots
    WHERE l.is_sample_data
)
INSERT INTO parking_slots (location_id, slot_number, floor, slot_type, status)
SELECT location_id, slot_number, floor, slot_type, 'Available'
FROM generated_slots
ON CONFLICT (location_id, slot_number) DO NOTHING;

INSERT INTO parking_rates (vehicle_type, hourly_rate, is_active, is_sample)
VALUES
    ('Motorcycle', 20.00, TRUE, TRUE),
    ('Car', 40.00, TRUE, TRUE),
    ('SUV/Van', 50.00, TRUE, TRUE)
ON CONFLICT (vehicle_type) WHERE is_active DO NOTHING;

INSERT INTO system_settings (setting_name, setting_value)
VALUES
    ('reservation_grace_minutes', '30'),
    ('reservation_window_days', '7'),
    ('cancellation_cutoff_minutes', '60'),
    ('reservation_early_arrival_minutes', '15'),
    ('max_slots_per_location', '20')
ON CONFLICT (setting_name) DO NOTHING;
