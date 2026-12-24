CREATE TABLE IF NOT EXISTS global_document_links (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    created_by INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS global_document_files (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    link_id INT UNSIGNED NOT NULL,
    batch CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    file_path VARCHAR(140) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    original_name VARCHAR(200) NOT NULL,
    analysis TEXT NULL,
    state ENUM('processing','ready','review','attached','duplicate') NOT NULL DEFAULT 'processing',
    application_id INT NULL,
    document_key VARCHAR(64) NULL,
    is_extra TINYINT NOT NULL DEFAULT 0,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_global_document_batch_file (link_id, batch, content_hash),
    KEY idx_global_document_batch (batch, id),
    KEY idx_global_document_application (application_id, content_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
