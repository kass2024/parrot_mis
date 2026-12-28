CREATE TABLE IF NOT EXISTS applicant_admission_letters (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_source ENUM('student_applications','malta_applications','turkey_applications') NOT NULL,
    application_id INT UNSIGNED NOT NULL,
    university_name VARCHAR(255) NOT NULL,
    original_name VARCHAR(190) NOT NULL,
    storage_name CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    uploaded_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_admission_letter_application (application_source, application_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
