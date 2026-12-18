<?php
declare(strict_types=1);

const EDU_MANDATE_TITLE = 'EDU MANDATE-PARROT CANADA VISA CONSULTANT CO. LTD';
const EDU_MANDATE_DOCUMENTS = ['identity_file' => 'Passport or ID', 'academic_file' => 'Transcript or certificate'];
const EDU_MANDATE_MAX_FILE_BYTES = 5 * 1024 * 1024;

function edu_mandate_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function edu_mandate_can_review(mysqli $conn): bool
{
    require_once __DIR__ . '/role.php';
    $viewer = pcvc_application_report_viewer($conn);
    return $viewer['id'] > 0 && $viewer['account_type'] === 'personal'
        && (pcvc_is_superadmin_role($viewer['role']) || pcvc_is_staff_role($viewer['role'])
            || pcvc_is_admission_manager_role($viewer['role']));
}

function edu_mandate_institutions(mysqli $conn): array
{
    return $conn->query(
        'SELECT i.id, i.country, i.name FROM edu_mandate_institutions i
         WHERE EXISTS (SELECT 1 FROM edu_mandate_programs p WHERE p.institution_id = i.id)
         ORDER BY i.country, i.name'
    )->fetch_all(MYSQLI_ASSOC);
}

function edu_mandate_programs(mysqli $conn, int $institutionId): array
{
    $stmt = $conn->prepare(
        'SELECT id, study_level, title, campus, specializations FROM edu_mandate_programs
         WHERE institution_id = ? ORDER BY title, study_level, campus, id'
    );
    $stmt->execute([$institutionId]);
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function edu_mandate_selected_program(mysqli $conn, int $programId, int $institutionId, string $country): ?array
{
    $stmt = $conn->prepare(
        'SELECT p.id, p.specializations FROM edu_mandate_programs p
         INNER JOIN edu_mandate_institutions i ON i.id = p.institution_id
         WHERE p.id = ? AND i.id = ? AND i.country = ?'
    );
    $stmt->execute([$programId, $institutionId, $country]);
    return $stmt->get_result()->fetch_assoc();
}

function edu_mandate_specializations(string $listed): array
{
    return $listed === '' ? [] : preg_split('/\s*;\s*/u', $listed, -1, PREG_SPLIT_NO_EMPTY);
}

function edu_mandate_storage_dir(): string
{
    // On cPanel the account's private directory is beside the site. XAMPP serves htdocs.
    $private = PHP_OS_FAMILY === 'Windows' ? dirname(__DIR__, 3) . '/mis-private' : dirname(__DIR__, 2) . '/private';
    return (getenv('EDU_MANDATE_STORAGE_DIR') ?: $private . '/edu-mandate');
}

function edu_mandate_store_document(string $field): string
{
    $file = $_FILES[$field] ?? [];
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    $label = EDU_MANDATE_DOCUMENTS[$field];
    if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException($label . ' could not be uploaded. Choose a file of 5 MB or less.');
    }
    if ($file['size'] > EDU_MANDATE_MAX_FILE_BYTES) {
        throw new InvalidArgumentException($label . ' must be 5 MB or less.');
    }
    $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($extensions[$mime])) {
        throw new InvalidArgumentException($label . ' must be a PDF, JPG, or PNG.');
    }
    $directory = edu_mandate_storage_dir();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the document directory.');
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
        throw new RuntimeException('Could not save the uploaded document.');
    }
    return $filename;
}
