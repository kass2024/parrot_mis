ALTER TABLE applicant_admission_letters
    ADD COLUMN IF NOT EXISTS pcloud_file_id VARCHAR(24) CHARACTER SET ascii DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS sent_message_id VARCHAR(255) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS sent_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS archive_origin ENUM('admit','sent_mail') NOT NULL DEFAULT 'admit',
    ADD INDEX IF NOT EXISTS ix_admission_letter_content (application_source, application_id, content_sha256);
