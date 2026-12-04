<?php
declare(strict_types=1);

/**
 * Canada Short Courses — live document upload (passport / CV / academic).
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new RuntimeException('Invalid request');
    }

    $isStaff = (string) ($_POST['staff_add'] ?? '') === '1';
    if ($isStaff) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    } else {
        if (session_status() === PHP_SESSION_NONE) {
            session_name('CANADA_SHORT_COURSES_FORM');
            session_start();
        }
    }

    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/helpers/canada_short_courses_schema.php';
    csc_ensure_schema($conn);

    $bagKey = '';
    if ($isStaff) {
        $adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
        if ($adminId <= 0) {
            throw new RuntimeException('Staff login required.');
        }
        $bagKey = 'staff_' . $adminId;
    } else {
        $token = csc_normalize_invite_token((string) ($_POST['invite_token'] ?? $_SESSION['csc_invite_token'] ?? ''));
        $invite = csc_find_invite_token($conn, $token);
        if (!csc_invite_is_usable($invite)) {
            throw new RuntimeException('This private link is no longer valid for uploads.');
        }
        $bagKey = $token;
        $_SESSION['csc_invite_token'] = $token;
    }

    $field = preg_replace('/[^a-z]/', '', strtolower((string) ($_POST['field'] ?? '')));
    if (!in_array($field, ['passport', 'cv', 'academic'], true)) {
        throw new RuntimeException('Unknown document type.');
    }

    if (empty($_FILES['file']) || (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $code = (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
        $map = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds server upload limit',
            UPLOAD_ERR_FORM_SIZE => 'File too large',
            UPLOAD_ERR_PARTIAL => 'Upload was interrupted — please try again',
            UPLOAD_ERR_NO_FILE => 'No file received',
            UPLOAD_ERR_NO_TMP_DIR => 'Server temp folder missing',
            UPLOAD_ERR_CANT_WRITE => 'Server could not write file',
            UPLOAD_ERR_EXTENSION => 'Upload blocked by server extension',
        ];
        throw new RuntimeException($map[$code] ?? ('Upload failed (code ' . $code . ')'));
    }

    $path = csc_store_upload($_FILES['file'], $field);
    $original = (string) ($_FILES['file']['name'] ?? 'Document');
    csc_session_uploads_set($bagKey, $field, $path, $original);

    echo json_encode([
        'success' => true,
        'message' => 'Document saved',
        'field' => $field,
        'file_path' => $path,
        'original_name' => $original,
        'size' => (int) ($_FILES['file']['size'] ?? 0),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
