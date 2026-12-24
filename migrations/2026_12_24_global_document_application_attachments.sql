CREATE TABLE IF NOT EXISTS global_document_attachments (
    file_id BIGINT UNSIGNED NOT NULL,
    application_id INT NOT NULL,
    document_key VARCHAR(64) NOT NULL DEFAULT 'other',
    is_duplicate TINYINT NOT NULL DEFAULT 0,
    created_application TINYINT NOT NULL DEFAULT 0,
    attached_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (file_id, application_id),
    KEY idx_global_attachment_application (application_id, is_duplicate, file_id),
    CONSTRAINT fk_global_attachment_file FOREIGN KEY (file_id) REFERENCES global_document_files (id) ON DELETE CASCADE,
    CONSTRAINT fk_global_attachment_application FOREIGN KEY (application_id) REFERENCES student_applications (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO global_document_attachments (file_id, application_id, document_key, is_duplicate)
SELECT f.id, f.application_id, COALESCE(NULLIF(f.document_key, ''), 'other'), f.state = 'duplicate'
FROM global_document_files f
INNER JOIN student_applications a ON a.id = f.application_id
WHERE f.state IN ('attached', 'duplicate');
