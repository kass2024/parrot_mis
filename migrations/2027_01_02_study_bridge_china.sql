-- StudyBridge China partner API: local copies of offers and files, plus the payment and alert history.
CREATE TABLE IF NOT EXISTS study_bridge_offers (
    kind ENUM('scholarship','program','university') NOT NULL,
    remote_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    code VARCHAR(64) NOT NULL DEFAULT '',
    title VARCHAR(255) NOT NULL DEFAULT '',
    university VARCHAR(255) NOT NULL DEFAULT '',
    city VARCHAR(120) NOT NULL DEFAULT '',
    province VARCHAR(120) NOT NULL DEFAULT '',
    degree VARCHAR(80) NOT NULL DEFAULT '',
    language VARCHAR(80) NOT NULL DEFAULT '',
    field VARCHAR(120) NOT NULL DEFAULT '',
    intake VARCHAR(80) NOT NULL DEFAULT '',
    coverage_type VARCHAR(20) NOT NULL DEFAULT '',
    deadline DATE DEFAULT NULL,
    tuition_original DECIMAL(14,2) DEFAULT NULL,
    tuition_after DECIMAL(14,2) DEFAULT NULL,
    currency VARCHAR(8) NOT NULL DEFAULT 'CNY',
    is_hot TINYINT(1) NOT NULL DEFAULT 0,
    is_open TINYINT(1) NOT NULL DEFAULT 1,
    payload LONGTEXT NOT NULL,
    sync_run VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '',
    synced_at DATETIME NOT NULL,
    PRIMARY KEY (kind, remote_id),
    KEY ix_sb_offer_list (kind, is_open, deadline)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_bridge_students (
    remote_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    application_id INT DEFAULT NULL,
    full_name VARCHAR(255) NOT NULL DEFAULT '',
    nationality VARCHAR(120) NOT NULL DEFAULT '',
    date_of_birth DATE DEFAULT NULL,
    email VARCHAR(190) NOT NULL DEFAULT '',
    passport_no VARCHAR(80) NOT NULL DEFAULT '',
    payload LONGTEXT NOT NULL,
    sent_by_admin_id INT DEFAULT NULL,
    created_at DATETIME NOT NULL,
    synced_at DATETIME NOT NULL,
    UNIQUE KEY uq_sb_student_application (application_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_bridge_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    student_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    category VARCHAR(100) NOT NULL,
    content_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    remote_url TEXT NOT NULL,
    attached TINYINT(1) NOT NULL DEFAULT 0,
    sent_by_admin_id INT DEFAULT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_sb_document (student_id, category, content_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_bridge_applications (
    remote_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    student_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    status VARCHAR(40) NOT NULL DEFAULT 'SUBMITTED',
    status_at DATETIME(3) DEFAULT NULL,
    offer_kind VARCHAR(20) NOT NULL DEFAULT '',
    offer_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    offer_title VARCHAR(255) NOT NULL DEFAULT '',
    student_name VARCHAR(255) NOT NULL DEFAULT '',
    alert_fees LONGTEXT DEFAULT NULL,
    documents_ready TINYINT(1) NOT NULL DEFAULT 0,
    payload LONGTEXT NOT NULL,
    applied_at DATETIME DEFAULT NULL,
    synced_at DATETIME NOT NULL,
    KEY ix_sb_application_student (student_id),
    KEY ix_sb_application_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_bridge_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    kind VARCHAR(30) NOT NULL,
    status ENUM('awaiting','processing','paid','failed','unknown','cancelled') NOT NULL DEFAULT 'awaiting',
    student_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    student_name VARCHAR(255) NOT NULL DEFAULT '',
    target_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    amount_note VARCHAR(255) NOT NULL DEFAULT '',
    body LONGTEXT NOT NULL,
    remote_application_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    response LONGTEXT DEFAULT NULL,
    message VARCHAR(500) NOT NULL DEFAULT '',
    requested_by INT NOT NULL,
    decided_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL,
    decided_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_sb_payment_request (request_id),
    KEY ix_sb_payment_status (status),
    KEY ix_sb_payment_target (kind, target_id, student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_bridge_alerts (
    event_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    event VARCHAR(80) NOT NULL,
    application_id VARCHAR(64) NOT NULL DEFAULT '',
    student_id VARCHAR(64) NOT NULL DEFAULT '',
    payload LONGTEXT NOT NULL,
    event_at DATETIME(3) DEFAULT NULL,
    received_at DATETIME NOT NULL,
    read_at DATETIME DEFAULT NULL,
    KEY ix_sb_alert_received (received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_bridge_state (
    name VARCHAR(60) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    value LONGTEXT NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
