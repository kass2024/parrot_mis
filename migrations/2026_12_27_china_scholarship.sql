ALTER TABLE italy_scholarship_settings
    ADD COLUMN IF NOT EXISTS shared_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL;

CREATE TABLE IF NOT EXISTS china_scholarship_invites (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    label VARCHAR(160) NOT NULL DEFAULT '',
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS china_scholarship_applications (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invite_id INT UNSIGNED NOT NULL UNIQUE,
    reference_id VARCHAR(24) CHARACTER SET ascii NOT NULL UNIQUE,
    full_name VARCHAR(180) NOT NULL,
    birth_date DATE NOT NULL,
    nationality VARCHAR(100) NOT NULL,
    email VARCHAR(254) NOT NULL,
    phone VARCHAR(42) NOT NULL,
    qualification VARCHAR(180) NOT NULL,
    previous_field VARCHAR(180) NOT NULL,
    program_level ENUM('bachelor', 'master', 'doctoral') NOT NULL,
    signature VARCHAR(180) NOT NULL,
    signed_on DATE NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    receipt_attempted_at DATETIME DEFAULT NULL,
    receipt_sent_at DATETIME DEFAULT NULL,
    reviewed_by INT UNSIGNED DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    approval_recipients JSON DEFAULT NULL,
    email_attempted_at DATETIME DEFAULT NULL,
    email_parts_sent SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    emailed_at DATETIME DEFAULT NULL,
    FOREIGN KEY (invite_id) REFERENCES china_scholarship_invites (id),
    KEY ix_china_scholarship_status (status, id),
    KEY ix_china_scholarship_receipt (receipt_sent_at, receipt_attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS china_scholarship_documents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_id INT UNSIGNED NOT NULL,
    kind VARCHAR(32) CHARACTER SET ascii NOT NULL,
    filename VARCHAR(40) CHARACTER SET ascii NOT NULL,
    UNIQUE KEY uq_china_scholarship_document (application_id, kind),
    FOREIGN KEY (application_id) REFERENCES china_scholarship_applications (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS china_scholarship_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    approval_recipients JSON DEFAULT NULL,
    shared_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
