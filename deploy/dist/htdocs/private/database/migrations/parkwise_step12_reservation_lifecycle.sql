-- Apply once to an existing ParkEase database. Back up the database first.
USE parking_system;

ALTER TABLE reservations
    MODIFY COLUMN status ENUM(
        'Pending',
        'Confirmed',
        'Checked-in',
        'Completed',
        'Cancelled',
        'Expired'
    ) NOT NULL DEFAULT 'Pending',
    ADD COLUMN cancellation_reason VARCHAR(500) NULL AFTER status;

ALTER TABLE qr_codes
    ADD COLUMN token_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER token_hash;

INSERT IGNORE INTO system_settings (setting_name, setting_value)
VALUES ('reservation_early_arrival_minutes', '15');
