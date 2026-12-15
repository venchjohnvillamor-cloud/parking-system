-- Apply once to an existing ParkEase database created before Step 4.
-- Back up the database first. New installs already include these changes
-- in database/schema.sql.
USE parking_system;

ALTER TABLE parking_rates
    DROP INDEX uq_parking_rates_vehicle_type,
    ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER hourly_rate,
    ADD COLUMN active_vehicle_type VARCHAR(32)
        GENERATED ALWAYS AS (
            CASE WHEN is_active = 1 THEN vehicle_type ELSE NULL END
        ) STORED AFTER is_active,
    ADD UNIQUE KEY uq_parking_rates_active_vehicle_type (active_vehicle_type);

INSERT IGNORE INTO system_settings (setting_name, setting_value) VALUES
    ('reservation_grace_minutes', '30'),
    ('reservation_window_days', '7'),
    ('cancellation_cutoff_minutes', '60');
