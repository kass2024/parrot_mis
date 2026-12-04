<?php
declare(strict_types=1);

/**
 * Turkish Aviation Training by UK Company — admission records (Türkiye).
 * Record-keeping only (no approval email). Private one-time invite links.
 */

function tav_ensure_schema(mysqli $conn): bool
{
    static $ran = false;
    static $ok = false;
    if ($ran) {
        return $ok;
    }
    $ran = true;

    $uploadDir = dirname(__DIR__) . '/uploads/turkish_aviation';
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

    $sql = "CREATE TABLE IF NOT EXISTS `turkish_aviation_applications` (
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
      `programme` VARCHAR(80) NOT NULL DEFAULT '',
      `a01e714_status` VARCHAR(40) NOT NULL DEFAULT '',
      `a01e714_number` VARCHAR(120) NOT NULL DEFAULT '',
      `alternative_programme` VARCHAR(220) NOT NULL DEFAULT '',
      `intake_month` TINYINT UNSIGNED NOT NULL DEFAULT 0,
      `intake_year` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
      `preferred_start_date` VARCHAR(120) NOT NULL DEFAULT '',
      `highest_education` VARCHAR(220) NOT NULL DEFAULT '',
      `school_institution` VARCHAR(220) NOT NULL DEFAULT '',
      `year_completed` VARCHAR(20) NOT NULL DEFAULT '',
      `has_secondary_certificate` TINYINT(1) NOT NULL DEFAULT 0,
      `other_qualification` VARCHAR(220) NOT NULL DEFAULT '',
      `work_experience` TEXT NULL,
      `english_level` VARCHAR(40) NOT NULL DEFAULT '',
      `english_certificate` VARCHAR(220) NOT NULL DEFAULT '',
      `accommodation` VARCHAR(40) NOT NULL DEFAULT '',
      `personal_statement` TEXT NULL,
      `passport_file` VARCHAR(255) NOT NULL DEFAULT '',
      `academic_file` VARCHAR(255) NOT NULL DEFAULT '',
      `cv_file` VARCHAR(255) NOT NULL DEFAULT '',
      `a01e714_file` VARCHAR(255) NOT NULL DEFAULT '',
      `status` ENUM('received','under_review','submitted','offer_received','rejected') NOT NULL DEFAULT 'received',
      `source` VARCHAR(20) NOT NULL DEFAULT 'public',
      `invite_token` VARCHAR(64) NOT NULL DEFAULT '',
      `counsellor` VARCHAR(160) NOT NULL DEFAULT '',
      `confirmed_course` VARCHAR(220) NOT NULL DEFAULT '',
      `confirmed_intake` VARCHAR(120) NOT NULL DEFAULT '',
      `admin_notes` TEXT NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uq_tav_reference` (`reference_id`),
      UNIQUE KEY `uq_tav_user` (`user_id`),
      KEY `idx_tav_status` (`status`),
      KEY `idx_tav_email` (`email`),
      KEY `idx_tav_programme` (`programme`),
      KEY `idx_tav_invite_token` (`invite_token`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    if (!$conn->query($sql)) {
        error_log('tav_ensure_schema failed: ' . $conn->error);
        return false;
    }

    $inviteSql = "CREATE TABLE IF NOT EXISTS `turkish_aviation_invite_tokens` (
      `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `token` CHAR(64) NOT NULL,
      `label` VARCHAR(160) NOT NULL DEFAULT '',
      `created_by_admin_id` INT UNSIGNED NOT NULL DEFAULT 0,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `opened_at` DATETIME NULL DEFAULT NULL,
      `used_at` DATETIME NULL DEFAULT NULL,
      `revoked_at` DATETIME NULL DEFAULT NULL,
      `application_id` INT UNSIGNED NULL DEFAULT NULL,
      `application_reference` VARCHAR(28) NOT NULL DEFAULT '',
      PRIMARY KEY (`id`),
      UNIQUE KEY `uq_tav_invite_token` (`token`),
      KEY `idx_tav_invite_used` (`used_at`),
      KEY `idx_tav_invite_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if (!$conn->query($inviteSql)) {
        error_log('tav_ensure_schema invite table failed: ' . $conn->error);
        return false;
    }

    $ok = true;

    return true;
}

function tav_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** @return array<string,array{label:string,fee:string,detail:string}> */
function tav_programmes(): array
{
    return [
        'cabin_crew' => [
            'label' => 'Cabin Crew Training – €1,490',
            'fee' => '€1,490',
            'detail' => 'EASA Cabin Crew Attestation (CCA) pathway; LGC Aviation CPD; airline practical training.',
        ],
        'ground_handling' => [
            'label' => 'Aircraft Ground Handling – €1,490',
            'fee' => '€1,490',
            'detail' => 'LGC CPD; Turkish Airlines Aviation Academy practical component. For candidates already holding A01E714 certification.',
        ],
        'ground_handling_cert' => [
            'label' => 'Aircraft Ground Handling with Additional Certification – €1,590',
            'fee' => '€1,590',
            'detail' => 'A01E714 training and certification for candidates without prior certification.',
        ],
    ];
}

function tav_programme_label(string $key): string
{
    $map = tav_programmes();

    return $map[$key]['label'] ?? ($key !== '' ? $key : '—');
}

/** @return array<int,string> */
function tav_intake_months(): array
{
    return [
        1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
        5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
        9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
    ];
}

/** @return array<string,string> */
function tav_status_labels(): array
{
    return [
        'received' => 'Received',
        'under_review' => 'Under review',
        'submitted' => 'Submitted',
        'offer_received' => 'Offer received',
        'rejected' => 'Rejected',
    ];
}

function tav_next_reference(mysqli $conn): string
{
    $year = date('Y');
    $prefix = 'TAV-' . $year . '-';
    $like = $prefix . '%';
    $stmt = $conn->prepare(
        'SELECT reference_id FROM turkish_aviation_applications WHERE reference_id LIKE ? ORDER BY id DESC LIMIT 1'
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

function tav_public_base_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'mis.visaconsultantcanada.com'));
    if ($host === '') {
        $host = 'mis.visaconsultantcanada.com';
    }

    return ($https ? 'https://' : 'http://') . $host;
}

function tav_invite_public_url(string $token): string
{
    return tav_public_base_url() . '/turkish-aviation-application.php?t=' . rawurlencode($token);
}

function tav_normalize_invite_token(string $token): string
{
    $token = strtolower(trim($token));
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return '';
    }

    return $token;
}

/** @return array<string,mixed>|null */
function tav_find_invite_token(mysqli $conn, string $token): ?array
{
    $token = tav_normalize_invite_token($token);
    if ($token === '') {
        return null;
    }
    $stmt = $conn->prepare('SELECT * FROM turkish_aviation_invite_tokens WHERE token = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return is_array($row) ? $row : null;
}

function tav_invite_is_usable(?array $row): bool
{
    if ($row === null) {
        return false;
    }
    if (!empty($row['revoked_at']) || !empty($row['used_at'])) {
        return false;
    }

    return tav_normalize_invite_token((string) ($row['token'] ?? '')) !== '';
}

/** @return array{ok:bool,token?:string,url?:string,error?:string} */
function tav_create_invite_token(mysqli $conn, int $adminId, string $label = ''): array
{
    tav_ensure_schema($conn);
    $token = bin2hex(random_bytes(32));
    $label = mb_substr(trim($label), 0, 160);
    $stmt = $conn->prepare(
        'INSERT INTO turkish_aviation_invite_tokens (token, label, created_by_admin_id) VALUES (?,?,?)'
    );
    if (!$stmt) {
        return ['ok' => false, 'error' => 'Could not create invite link.'];
    }
    $stmt->bind_param('ssi', $token, $label, $adminId);
    if (!$stmt->execute()) {
        $stmt->close();

        return ['ok' => false, 'error' => 'Could not create invite link.'];
    }
    $stmt->close();

    return ['ok' => true, 'token' => $token, 'url' => tav_invite_public_url($token)];
}

function tav_mark_invite_opened(mysqli $conn, string $token): void
{
    $token = tav_normalize_invite_token($token);
    if ($token === '') {
        return;
    }
    $stmt = $conn->prepare(
        'UPDATE turkish_aviation_invite_tokens
         SET opened_at = COALESCE(opened_at, NOW())
         WHERE token = ? AND used_at IS NULL AND revoked_at IS NULL'
    );
    if ($stmt) {
        $stmt->bind_param('s', $token);
        $stmt->execute();
        $stmt->close();
    }
}

function tav_mark_invite_used(mysqli $conn, string $token, int $applicationId, string $reference): bool
{
    $token = tav_normalize_invite_token($token);
    if ($token === '' || $applicationId <= 0) {
        return false;
    }
    $stmt = $conn->prepare(
        'UPDATE turkish_aviation_invite_tokens
         SET used_at = NOW(), application_id = ?, application_reference = ?
         WHERE token = ? AND used_at IS NULL AND revoked_at IS NULL'
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('iss', $applicationId, $reference, $token);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();

    return $ok;
}

function tav_revoke_invite_token(mysqli $conn, int $inviteId): bool
{
    if ($inviteId <= 0) {
        return false;
    }
    $stmt = $conn->prepare(
        'UPDATE turkish_aviation_invite_tokens
         SET revoked_at = NOW()
         WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL'
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $inviteId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();

    return $ok;
}

function tav_store_upload(array $file, string $prefix): string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('Please upload the required documents.');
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
    $dir = dirname(__DIR__) . '/uploads/turkish_aviation';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Upload folder is not available.');
    }
    $name = $prefix . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save an uploaded document.');
    }

    return 'uploads/turkish_aviation/' . $name;
}

function tav_normalize_saved_upload_path(string $path): string
{
    $path = str_replace('\\', '/', trim($path));
    $path = ltrim($path, '/');
    if ($path === '' || str_contains($path, '..')) {
        return '';
    }
    if (!preg_match('#^uploads/turkish_aviation/[a-zA-Z0-9._-]+$#', $path)) {
        return '';
    }
    $abs = dirname(__DIR__) . '/' . $path;
    if (!is_file($abs)) {
        return '';
    }

    return $path;
}

function tav_resolve_document(array $file, string $savedPath, string $prefix, bool $required = true): string
{
    $saved = tav_normalize_saved_upload_path($savedPath);
    if ($saved !== '') {
        return $saved;
    }
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            throw new RuntimeException('Please upload passport and academic documents.');
        }

        return '';
    }

    return tav_store_upload($file, $prefix);
}

/** @return array<string,array{path:string,name:string}> */
function tav_session_uploads_bag(string $bagKey): array
{
    if ($bagKey === '') {
        return [];
    }
    if (!isset($_SESSION['tav_live_uploads']) || !is_array($_SESSION['tav_live_uploads'])) {
        $_SESSION['tav_live_uploads'] = [];
    }
    $bag = $_SESSION['tav_live_uploads'][$bagKey] ?? [];

    return is_array($bag) ? $bag : [];
}

function tav_session_uploads_set(string $bagKey, string $field, string $path, string $name): void
{
    if ($bagKey === '' || !in_array($field, ['passport', 'academic', 'cv', 'a01e714'], true)) {
        return;
    }
    $path = tav_normalize_saved_upload_path($path);
    if ($path === '') {
        return;
    }
    if (!isset($_SESSION['tav_live_uploads']) || !is_array($_SESSION['tav_live_uploads'])) {
        $_SESSION['tav_live_uploads'] = [];
    }
    $_SESSION['tav_live_uploads'][$bagKey][$field] = [
        'path' => $path,
        'name' => mb_substr(trim($name), 0, 180),
    ];
}

function tav_session_uploads_clear(string $bagKey): void
{
    if ($bagKey === '') {
        return;
    }
    unset($_SESSION['tav_live_uploads'][$bagKey]);
}
