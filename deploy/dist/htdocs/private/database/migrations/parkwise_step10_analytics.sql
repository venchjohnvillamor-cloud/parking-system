-- Apply once to an existing ParkEase database created before Step 10.
-- Back up the database first. New installs already include these fields
-- in database/schema.sql.
USE parking_system;

ALTER TABLE parking_sessions
    ADD COLUMN is_test_data TINYINT(1) NOT NULL DEFAULT 0 AFTER active_slot_id,
    ADD KEY idx_parking_sessions_test_entry (is_test_data, entry_time);

ALTER TABLE payments
    ADD COLUMN is_test_data TINYINT(1) NOT NULL DEFAULT 0 AFTER payment_status,
    ADD KEY idx_payments_test_created_status (is_test_data, created_at, payment_status);
