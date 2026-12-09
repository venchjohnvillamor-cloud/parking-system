ALTER TABLE bookings
    ADD COLUMN rate_first_period_hours SMALLINT UNSIGNED NULL AFTER amount,
    ADD COLUMN rate_first_period_amount DECIMAL(10, 2) NULL AFTER rate_first_period_hours,
    ADD COLUMN rate_additional_hour_amount DECIMAL(10, 2) NULL AFTER rate_first_period_amount,
    ADD COLUMN receipt_number VARCHAR(40) NULL AFTER paid_at,
    ADD COLUMN is_test_data TINYINT(1) NOT NULL DEFAULT 0 AFTER qr_token,
    ADD UNIQUE KEY uq_bookings_receipt_number (receipt_number),
    ADD KEY idx_bookings_status_expiry (status, expires_at, slot_id),
    ADD KEY idx_bookings_test_booking_time (is_test_data, booking_time);
