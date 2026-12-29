ALTER TABLE missing_document_notifications
    ADD INDEX IF NOT EXISTS ix_missing_doc_requested_at (requested_at, id);
