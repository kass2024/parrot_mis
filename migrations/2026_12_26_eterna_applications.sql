CREATE TABLE IF NOT EXISTS eterna_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference_id CHAR(20) NOT NULL,
    full_name VARCHAR(180) NOT NULL,
    email VARCHAR(254) NOT NULL,
    course VARCHAR(180) NOT NULL,
    form_data JSON NOT NULL,
    documents JSON NOT NULL,
    status ENUM('pending', 'reviewed') NOT NULL DEFAULT 'pending',
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_eterna_application_reference (reference_id),
    KEY idx_eterna_application_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
