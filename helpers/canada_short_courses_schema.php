<?php
declare(strict_types=1);

/**
 * Canada Short Courses — Career Technical Centre admission records.
 * Record-keeping only (no approval email).
 */

function csc_ensure_schema(mysqli $conn): bool
{
    static $ran = false;
    static $ok = false;
    if ($ran) {
        return $ok;
    }
    $ran = true;

    $uploadDir = dirname(__DIR__) . '/uploads/canada_short_courses';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
    $htaccess = $uploadDir . '/.htaccess';
    if (is_dir($uploadDir) && !is_file($htaccess)) {
        @file_put_contents(
            $htaccess,
            "# Block direct HTTP access.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
        );
    }

    $sql = "CREATE TABLE IF NOT EXISTS `canada_short_courses_applications` (
      `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `user_id` VARCHAR(80) NOT NULL,
      `reference_id` VARCHAR(28) NOT NULL,
      `full_name` VARCHAR(200) NOT NULL,
      `date_of_birth` DATE NULL,
      `nationality` VARCHAR(120) NOT NULL DEFAULT '',
      `passport_number` VARCHAR(80) NOT NULL DEFAULT '',
      `country_of_residence` VARCHAR(120) NOT NULL DEFAULT '',
      `email` VARCHAR(150) NOT NULL,
      `phone` VARCHAR(60) NOT NULL DEFAULT '',
      `trade_category` VARCHAR(80) NOT NULL DEFAULT '',
      `preferred_course` VARCHAR(220) NOT NULL DEFAULT '',
      `alternative_course` VARCHAR(220) NOT NULL DEFAULT '',
      `intake_month` TINYINT UNSIGNED NOT NULL DEFAULT 0,
      `intake_year` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
      `preferred_duration` VARCHAR(120) NOT NULL DEFAULT '',
      `highest_education` VARCHAR(220) NOT NULL DEFAULT '',
      `school_institution` VARCHAR(220) NOT NULL DEFAULT '',
      `year_completed` VARCHAR(20) NOT NULL DEFAULT '',
      `has_secondary_certificate` TINYINT(1) NOT NULL DEFAULT 0,
      `work_experience` TEXT NULL,
      `english_conversational` TINYINT(1) NOT NULL DEFAULT 0,
      `english_assessment` TINYINT(1) NOT NULL DEFAULT 0,
      `accommodation` VARCHAR(40) NOT NULL DEFAULT '',
      `personal_statement` TEXT NULL,
      `passport_file` VARCHAR(255) NOT NULL DEFAULT '',
      `cv_file` VARCHAR(255) NOT NULL DEFAULT '',
      `academic_file` VARCHAR(255) NOT NULL DEFAULT '',
      `status` ENUM('received','under_review','submitted','offer_received','rejected') NOT NULL DEFAULT 'received',
      `source` VARCHAR(20) NOT NULL DEFAULT 'public',
      `counsellor` VARCHAR(160) NOT NULL DEFAULT '',
      `confirmed_course` VARCHAR(220) NOT NULL DEFAULT '',
      `confirmed_intake` VARCHAR(120) NOT NULL DEFAULT '',
      `admin_notes` TEXT NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uq_csc_reference` (`reference_id`),
      UNIQUE KEY `uq_csc_user` (`user_id`),
      KEY `idx_csc_status` (`status`),
      KEY `idx_csc_email` (`email`),
      KEY `idx_csc_trade` (`trade_category`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    if (!$conn->query($sql)) {
        error_log('csc_ensure_schema failed: ' . $conn->error);
        return false;
    }
    $ok = true;

    return true;
}

function csc_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** @return array<string,string> */
function csc_trade_categories(): array
{
    return [
        'construction' => 'Construction & Building Trades (9 courses)',
        'automotive' => 'Automotive & Heavy Mechanics (4 courses)',
        'health' => 'Health & Community Care (5 courses)',
        'hospitality' => 'Hospitality, Culinary & Tourism (7 courses)',
        'business' => 'Business & Office Administration (5 courses)',
        'it' => 'Information Technology & Digital Skills (6 courses)',
        'early_childhood' => 'Early Childhood & Education Support (3 courses)',
        'industrial' => 'Industrial, Marine & Logistics (7 courses)',
        'fashion' => 'Fashion, Beauty & Personal Care',
        'agriculture' => 'Agriculture & Farming',
    ];
}

function csc_trade_label(string $key): string
{
    $map = csc_trade_categories();

    return $map[$key] ?? ($key !== '' ? $key : '—');
}

/** @return array<int,string> */
function csc_intake_months(): array
{
    return [
        1 => 'January',
        2 => 'February',
        3 => 'March',
        4 => 'April',
        5 => 'May',
        6 => 'June',
        7 => 'July',
        8 => 'August',
        9 => 'September',
        10 => 'October',
        11 => 'November',
        12 => 'December',
    ];
}

/** @return array<string,string> */
function csc_status_labels(): array
{
    return [
        'received' => 'Received',
        'under_review' => 'Under review',
        'submitted' => 'Submitted',
        'offer_received' => 'Offer received',
        'rejected' => 'Rejected',
    ];
}

function csc_next_reference(mysqli $conn): string
{
    $year = date('Y');
    $prefix = 'CSC-' . $year . '-';
    $like = $prefix . '%';
    $stmt = $conn->prepare(
        'SELECT reference_id FROM canada_short_courses_applications WHERE reference_id LIKE ? ORDER BY id DESC LIMIT 1'
    );
    $next = 1;
    if ($stmt) {
        $stmt->bind_param('s', $like);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            $next = (int) substr((string) $row['reference_id'], -4) + 1;
        }
    }

    return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
}

function csc_store_upload(array $file, string $prefix): string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('Please upload passport, CV, and academic documents.');
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('One of the document uploads failed. Try again.');
    }
    if ((int) ($file['size'] ?? 0) > 8 * 1024 * 1024) {
        throw new RuntimeException('Each document must be 8 MB or smaller.');
    }
    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'webp'];
    if (!in_array($ext, $allowed, true)) {
        throw new RuntimeException('Upload PDF, Word, or image files only.');
    }
    $dir = dirname(__DIR__) . '/uploads/canada_short_courses';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Upload folder is not available.');
    }
    $name = $prefix . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save an uploaded document.');
    }

    return 'uploads/canada_short_courses/' . $name;
}
