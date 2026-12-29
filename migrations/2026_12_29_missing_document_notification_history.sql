CREATE TABLE IF NOT EXISTS missing_document_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_id INT NOT NULL,
    staff_admin_id INT NOT NULL,
    staff_name VARCHAR(180) NOT NULL,
    student_name VARCHAR(255) NOT NULL,
    document_labels JSON NOT NULL,
    whatsapp_recipient VARCHAR(32) DEFAULT NULL,
    email_recipient VARCHAR(254) DEFAULT NULL,
    whatsapp_status ENUM('not_requested','pending','sent','failed','skipped','unknown') NOT NULL,
    email_status ENUM('not_requested','pending','sent','failed','unknown') NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    legacy_watcher_id INT UNSIGNED DEFAULT NULL,
    UNIQUE KEY uq_missing_doc_legacy (legacy_watcher_id),
    KEY ix_missing_doc_application_history (application_id, requested_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The older tracker kept only the most recent successful request per staff member and application.
SET @pcvc_missing_doc_backfill = IF(
    EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'missing_docs_notify_watchers'),
    'INSERT INTO missing_document_notifications
        (application_id, staff_admin_id, staff_name, student_name, document_labels, whatsapp_status,
         email_status, requested_at, legacy_watcher_id)
     SELECT w.student_application_id, w.admin_id,
         LEFT(COALESCE(NULLIF(TRIM(s.full_name), ''''), NULLIF(TRIM(CONCAT_WS('' '', s.first_name, s.last_name)), ''''),
             NULLIF(TRIM(s.username), ''''), CONCAT(''Account #'', w.admin_id)), 180),
         LEFT(COALESCE(NULLIF(TRIM(CONCAT_WS('' '', a.first_name, a.last_name)), ''''), ''Applicant''), 255),
         w.requested_docs, ''unknown'', ''unknown'', w.last_notified_at, w.id
     FROM missing_docs_notify_watchers w
     JOIN student_applications a ON a.id = w.student_application_id
     LEFT JOIN admins s ON s.id = w.admin_id
     WHERE CASE WHEN JSON_VALID(w.requested_docs) THEN JSON_TYPE(w.requested_docs) = ''ARRAY'' ELSE 0 END
       AND NOT EXISTS (SELECT 1 FROM missing_document_notifications n
           WHERE n.application_id = w.student_application_id AND n.staff_admin_id = w.admin_id
             AND n.legacy_watcher_id IS NULL)
     ON DUPLICATE KEY UPDATE legacy_watcher_id = VALUES(legacy_watcher_id)',
    'DO 0'
);
PREPARE pcvc_missing_doc_backfill FROM @pcvc_missing_doc_backfill;
EXECUTE pcvc_missing_doc_backfill;
DEALLOCATE PREPARE pcvc_missing_doc_backfill;
