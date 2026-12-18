ALTER TABLE edu_mandate_applications
    ADD COLUMN IF NOT EXISTS status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS reviewed_by INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS reviewed_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS receipt_queued_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS receipt_attempted_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS receipt_sent_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS approval_recipients JSON DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS email_attempted_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS emailed_at DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS email_parts_sent SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    ADD INDEX IF NOT EXISTS edu_mandate_review_queue (status, emailed_at, email_attempted_at);

CREATE TABLE IF NOT EXISTS edu_mandate_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    application_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(30) NOT NULL,
    filename VARCHAR(80) NOT NULL,
    PRIMARY KEY (id),
    KEY edu_mandate_document_application (application_id, id),
    CONSTRAINT edu_mandate_document_application_fk FOREIGN KEY (application_id)
        REFERENCES edu_mandate_applications (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS edu_mandate_settings (
    id TINYINT UNSIGNED NOT NULL,
    approval_recipients JSON NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
