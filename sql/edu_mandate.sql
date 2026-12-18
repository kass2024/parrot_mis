CREATE TABLE IF NOT EXISTS edu_mandate_institutions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    country VARCHAR(100) NOT NULL,
    name VARCHAR(255) NOT NULL,
    name_only_source VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    UNIQUE KEY edu_mandate_country_school (country, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS edu_mandate_programs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id INT UNSIGNED NOT NULL,
    source_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    study_level VARCHAR(100) NOT NULL,
    title VARCHAR(512) NOT NULL,
    campus VARCHAR(100) NOT NULL,
    specializations TEXT NOT NULL,
    workbook_reference VARCHAR(255) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY edu_mandate_program_source (source_key),
    KEY edu_mandate_program_school (institution_id),
    CONSTRAINT edu_mandate_program_school_fk FOREIGN KEY (institution_id)
        REFERENCES edu_mandate_institutions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS edu_mandate_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference_id CHAR(17) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    full_name VARCHAR(180) NOT NULL,
    email VARCHAR(254) NOT NULL,
    phone VARCHAR(50) NOT NULL,
    residence VARCHAR(100) NOT NULL DEFAULT '',
    highest_qualification VARCHAR(180) NOT NULL DEFAULT '',
    program_id INT UNSIGNED NOT NULL,
    specialization VARCHAR(512) NOT NULL DEFAULT '',
    identity_file VARCHAR(80) NOT NULL DEFAULT '',
    academic_file VARCHAR(80) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY edu_mandate_application_reference (reference_id),
    CONSTRAINT edu_mandate_application_program_fk FOREIGN KEY (program_id)
        REFERENCES edu_mandate_programs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
