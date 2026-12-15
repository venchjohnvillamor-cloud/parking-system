-- Back up the database before applying this migration.
-- Removes lot-map metadata and adds the configurable per-location slot cap.
USE parking_system;

ALTER TABLE parking_locations
    DROP CHECK chk_parking_locations_coordinates,
    DROP COLUMN latitude,
    DROP COLUMN longitude,
    DROP COLUMN image_path;

ALTER TABLE parking_slots
    DROP CHECK chk_parking_slots_image_position,
    DROP COLUMN pos_x,
    DROP COLUMN pos_y,
    DROP COLUMN `width`,
    DROP COLUMN `height`;

INSERT IGNORE INTO system_settings (setting_name, setting_value)
VALUES ('max_slots_per_location', '20');
