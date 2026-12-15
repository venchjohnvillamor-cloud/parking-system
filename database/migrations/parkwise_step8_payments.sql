-- Apply once to an existing ParkEase database created before Step 8.
-- Back up the database first. New installs already include these fields
-- in database/schema.sql.
USE parking_system;

ALTER TABLE payments
    ADD COLUMN amount_received DECIMAL(10, 2) NULL AFTER amount,
    ADD COLUMN hourly_rate DECIMAL(10, 2) NULL AFTER amount_received,
    ADD COLUMN attendant_id BIGINT UNSIGNED NULL AFTER hourly_rate;

UPDATE payments
SET amount_received = amount
WHERE amount_received IS NULL;

ALTER TABLE payments
    MODIFY COLUMN amount_received DECIMAL(10, 2) NOT NULL,
    ADD KEY idx_payments_attendant_created (attendant_id, created_at),
    ADD CONSTRAINT fk_payments_attendant
        FOREIGN KEY (attendant_id) REFERENCES users (user_id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT chk_payments_amount_received CHECK (amount_received >= amount),
    ADD CONSTRAINT chk_payments_hourly_rate CHECK (hourly_rate IS NULL OR hourly_rate > 0);
