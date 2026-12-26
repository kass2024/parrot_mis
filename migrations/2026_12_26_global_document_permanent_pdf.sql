ALTER TABLE global_document_links
    MODIFY expires_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS share_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN IF NOT EXISTS shared_slot TINYINT UNSIGNED NULL,
    ADD UNIQUE KEY IF NOT EXISTS uq_global_document_shared_slot (shared_slot);

ALTER TABLE global_document_files
    MODIFY state ENUM('processing','ready','review','attached','duplicate','split') NOT NULL DEFAULT 'processing',
    ADD COLUMN IF NOT EXISTS source_file_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS page_start INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS page_end INT UNSIGNED NULL;
