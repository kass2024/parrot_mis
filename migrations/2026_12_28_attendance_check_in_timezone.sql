ALTER TABLE attendance
    ADD COLUMN IF NOT EXISTS check_in_timezone VARCHAR(64) DEFAULT NULL AFTER check_in_time;
