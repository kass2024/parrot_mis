ALTER TABLE global_document_files
    ADD COLUMN IF NOT EXISTS uploaded_by_admin_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS uploaded_by_name VARCHAR(180) NULL,
    ADD COLUMN IF NOT EXISTS upload_source ENUM('account','shared_link') NULL;

ALTER TABLE global_document_attachments
    ADD COLUMN IF NOT EXISTS attached_by_admin_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS attached_by_name VARCHAR(180) NULL,
    ADD COLUMN IF NOT EXISTS attachment_method ENUM('automatic','retry','manual','manual_override') NULL;
