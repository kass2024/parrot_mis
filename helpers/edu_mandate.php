<?php
declare(strict_types=1);

const EDU_MANDATE_TITLE = 'EDU MANDATE-PARROT CANADA VISA CONSULTANT CO. LTD';
const EDU_MANDATE_DOCUMENTS = [
    'identity_file' => ['Passport or ID', 'A copy of your current passport or ID.'],
    'academic_file' => ['Academic transcripts', 'Transcripts, certificates, and degrees from age 16 onward.'],
    'cv_file' => ['Work experience or CV', 'Your CV or work history since age 18.'],
    'english_file' => ['English language evidence', 'IELTS or an equivalent certificate, if available.'],
    'photo_file' => ['Passport photo', 'A recent passport-sized photograph.'],
];
const EDU_MANDATE_MAX_FILE_BYTES = 8 * 1024 * 1024;
const EDU_MANDATE_FILE_TYPES = [
    'pdf' => 'application/pdf',
    'jpg' => 'image/jpeg',
    'png' => 'image/png',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];

function edu_mandate_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function edu_mandate_can_review(array $viewer): bool
{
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

function edu_mandate_search_programs(mysqli $conn, string $search, string $country, int $institution): array
{
    $words = preg_split('/[^\p{L}\p{N}]+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($words === []) {
        return [];
    }
    $conditions = ["(? = '' OR i.country = ?)", '(? = 0 OR i.id = ?)'];
    $params = [$country, $country, $institution, $institution];
    foreach (array_slice($words, 0, 8) as $word) {
        $conditions[] = "CONCAT_WS(' ', p.title, i.name, i.country, p.campus, p.study_level, p.specializations) LIKE ?";
        $params[] = '%' . $word . '%';
    }
    $params[] = str_replace(['%', '_', '\\'], '', trim($search)) . '%';
    $stmt = $conn->prepare(
        'SELECT p.id, p.title, p.study_level, p.campus, i.id AS institution_id, i.name AS institution, i.country
         FROM edu_mandate_programs p JOIN edu_mandate_institutions i ON i.id = p.institution_id
         WHERE ' . implode(' AND ', $conditions) . ' ORDER BY (p.title LIKE ?) DESC, p.title, i.name, p.id LIMIT 18'
    );
    $stmt->execute($params);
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

function edu_mandate_uploads(string $field): array
{
    $file = $_FILES[$field] ?? [];
    if (!is_array($file['error'] ?? null)) {
        return [$file];
    }
    $files = [];
    foreach ($file['error'] as $index => $error) {
        $files[] = ['error' => $error, 'tmp_name' => $file['tmp_name'][$index] ?? null, 'size' => $file['size'][$index] ?? 0];
    }
    return $files;
}

function edu_mandate_store_document(string $field, array $file): string
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    [$label] = EDU_MANDATE_DOCUMENTS[$field];
    if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException($label . ' could not be uploaded. Choose a file of 8 MB or less.');
    }
    if ($file['size'] > EDU_MANDATE_MAX_FILE_BYTES) {
        throw new InvalidArgumentException($label . ' must be 8 MB or less.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extension = array_search($mime, EDU_MANDATE_FILE_TYPES, true);
    if ($extension === false && $mime === 'application/zip' && class_exists(ZipArchive::class)) {
        $archive = new ZipArchive();
        if ($archive->open($file['tmp_name'], ZipArchive::RDONLY) === true) {
            if ($archive->locateName('word/document.xml') !== false && $archive->locateName('[Content_Types].xml') !== false) {
                $extension = 'docx';
            }
            $archive->close();
        }
    }
    if ($extension === false) {
        throw new InvalidArgumentException($label . ' must be a PDF, JPG, PNG, DOC, or DOCX.');
    }
    $directory = edu_mandate_storage_dir();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the document directory.');
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
        throw new RuntimeException('Could not save the uploaded document.');
    }
    return $filename;
}

function edu_mandate_document_path(string $filename): ?string
{
    if (!preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png|doc|docx)$/D', $filename)) {
        return null;
    }
    $path = edu_mandate_storage_dir() . '/' . $filename;
    return is_file($path) && is_readable($path) ? $path : null;
}

function edu_mandate_document_groups(mysqli $conn, array $applications): array
{
    $groups = [];
    if ($applications === []) {
        return $groups;
    }
    foreach ($applications as $application) {
        foreach (['identity_file', 'academic_file'] as $kind) {
            if ($application[$kind] !== '') {
                $groups[$application['id']][] = ['id' => null, 'kind' => $kind, 'filename' => $application[$kind]];
            }
        }
    }
    $ids = array_column($applications, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("SELECT id, application_id, kind, filename FROM edu_mandate_documents WHERE application_id IN ($placeholders) ORDER BY id");
    $stmt->execute($ids);
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $document) {
        $groups[$document['application_id']][] = $document;
    }
    return $groups;
}
