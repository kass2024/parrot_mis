-- Migration: Add 5 new academic document columns to student_applications
-- so both Student Application Report and Self Registration support all 14 documents.

ALTER TABLE `student_applications`
    ADD COLUMN IF NOT EXISTS `masters_certificate` VARCHAR(500) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `masters_transcripts` TEXT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `bachelors_degree` VARCHAR(500) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `secondary_school_reports` TEXT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `advanced_level_certificates` VARCHAR(500) NULL DEFAULT NULL;
