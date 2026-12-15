-- Apply once to an existing ParkEase database before running the default
-- test-user seeder. Back up the database first.
USE parking_system;

ALTER TABLE users
    ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER role;
