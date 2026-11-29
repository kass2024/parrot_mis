CREATE TABLE IF NOT EXISTS rotman_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference_id CHAR(19) NOT NULL,
    given_name VARCHAR(200) NOT NULL,
    surname VARCHAR(200) NOT NULL,
    email VARCHAR(254) NOT NULL,
    form_data JSON NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    emailed_at DATETIME DEFAULT NULL,
    email_attempted_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY rotman_reference (reference_id),
    KEY rotman_review_queue (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
