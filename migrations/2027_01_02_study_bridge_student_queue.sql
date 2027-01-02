-- Students approved in the MIS while StudyBridge is unreachable or its key is not active yet.
CREATE TABLE IF NOT EXISTS study_bridge_student_queue (
    application_id INT NOT NULL PRIMARY KEY,
    draft LONGTEXT NOT NULL,
    status ENUM('pending','sent') NOT NULL DEFAULT 'pending',
    message VARCHAR(500) NOT NULL DEFAULT '',
    remote_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    requested_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY ix_sb_queue_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
