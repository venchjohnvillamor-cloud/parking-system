-- Apply once to an existing ParkEase database created before Step 5.
-- Back up the database first. New installs already include these changes
-- in database/schema.sql.
USE parking_system;

ALTER TABLE qr_codes
    DROP CHECK chk_qr_codes_reference,
    MODIFY COLUMN expires_at DATETIME NULL,
    ADD COLUMN token_type ENUM('Vehicle', 'Reservation', 'Session') NULL AFTER vehicle_id,
    ADD COLUMN is_single_use TINYINT(1) NOT NULL DEFAULT 1 AFTER expires_at;

UPDATE qr_codes
SET token_type = CASE
    WHEN reservation_id IS NOT NULL THEN 'Reservation'
    WHEN session_id IS NOT NULL THEN 'Session'
    ELSE 'Vehicle'
END
WHERE token_type IS NULL;

ALTER TABLE qr_codes
    DROP FOREIGN KEY fk_qr_codes_vehicle,
    DROP FOREIGN KEY fk_qr_codes_reservation,
    DROP FOREIGN KEY fk_qr_codes_session,
    ADD CONSTRAINT fk_qr_codes_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES vehicles (vehicle_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT fk_qr_codes_reservation
        FOREIGN KEY (reservation_id) REFERENCES reservations (reservation_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT fk_qr_codes_session
        FOREIGN KEY (session_id) REFERENCES parking_sessions (session_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE qr_codes
    MODIFY COLUMN token_type ENUM('Vehicle', 'Reservation', 'Session') NOT NULL,
    ADD COLUMN active_vehicle_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE WHEN token_type = 'Vehicle' AND status = 'Active' THEN vehicle_id ELSE NULL END
        ) STORED AFTER status,
    ADD UNIQUE KEY uq_qr_codes_active_vehicle (active_vehicle_id),
    ADD KEY idx_qr_codes_vehicle_type_status (vehicle_id, token_type, status),
    ADD CONSTRAINT chk_qr_codes_reference CHECK (
        (
            token_type = 'Vehicle'
            AND reservation_id IS NULL AND session_id IS NULL
            AND expires_at IS NULL AND is_single_use = 0
            AND is_used = 0 AND used_at IS NULL
        )
        OR (token_type = 'Reservation' AND reservation_id IS NOT NULL AND expires_at IS NOT NULL)
        OR (token_type = 'Session' AND session_id IS NOT NULL AND expires_at IS NOT NULL)
    );
