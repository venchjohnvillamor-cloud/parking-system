-- Apply once to an existing ParkEase database created before Step 6.
-- Back up the database first. New installs already include this index
-- in database/schema.sql.
USE parking_system;

ALTER TABLE reservations
    DROP INDEX idx_reservations_slot_interval_status,
    ADD KEY idx_reservations_slot_status_interval (slot_id, status, start_time, end_time);
