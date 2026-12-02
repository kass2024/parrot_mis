<?php
declare(strict_types=1);

/**
 * Ensure work contract tables exist (mirror partner_contracts / partner_signatures).
 */
function pcvc_ensure_work_contracts_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS work_contracts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            contract_token VARCHAR(64) NOT NULL,
            language VARCHAR(16) NOT NULL DEFAULT 'english',
            status VARCHAR(32) NOT NULL DEFAULT 'pending',
            company_name VARCHAR(255) NULL,
            registration_number VARCHAR(255) NULL,
            company_email VARCHAR(255) NULL,
            company_phone VARCHAR(64) NULL,
            company_address TEXT NULL,
            representative_name VARCHAR(255) NULL,
            representative_title VARCHAR(255) NULL,
            representative_email VARCHAR(255) NULL,
            signed_date DATE NULL,
            signature_image LONGTEXT NULL,
            pdf_path VARCHAR(512) NULL,
            sent_at DATETIME NULL,
            signed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_work_contract_token (contract_token),
            KEY idx_work_contracts_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Existing installs: add registration_number if missing
    $col = $conn->query("SHOW COLUMNS FROM work_contracts LIKE 'registration_number'");
    if ($col && $col->num_rows === 0) {
        $conn->query("ALTER TABLE work_contracts ADD COLUMN registration_number VARCHAR(255) NULL AFTER company_name");
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS work_signatures (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            contract_id INT UNSIGNED NOT NULL,
            company_name VARCHAR(255) NULL,
            representative_name VARCHAR(255) NULL,
            representative_email VARCHAR(255) NULL,
            signed_date DATE NULL,
            signature_image LONGTEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_work_signatures_contract (contract_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $done = true;
}
