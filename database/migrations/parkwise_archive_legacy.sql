-- One-time migration from the earlier parking_system schema.
-- Back up the database first. This preserves old records under legacy_* names.
USE parking_system;

SET FOREIGN_KEY_CHECKS = 0;

RENAME TABLE
    users TO legacy_users,
    parking_slots TO legacy_parking_slots,
    parking_rates TO legacy_parking_rates,
    bookings TO legacy_bookings;

SET FOREIGN_KEY_CHECKS = 1;

-- After this script succeeds, import database/schema.sql to create the
-- Parkwise tables and seed location, slots, and sample rates.
