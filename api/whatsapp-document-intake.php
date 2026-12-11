<?php
declare(strict_types=1);

/**
 * API: WhatsApp Document Intake (called by parrotcanada.site VPS)
 *
 * Auth: Header `X-MIS-Intake-Token: <token>` or `Authorization: Bearer <token>`
 * GET  ?action=health  -> returns configuration status
 * POST multipart/form-data (`file`, `phone`, `email`, `caption`, `source_message_id`, `override_doc_key`)
 *   or JSON (`file_base64`, `filename`, `mime_type`, `phone`, `email`, `caption`, `source_message_id`, `override_doc_key`)
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../helpers/whatsapp_document_intake.php';

function pcvc_wa_intake_json(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Verify shared intake token
$expected = pcvc_wa_intake_expected_token();
if ($expected === '') {
    pcvc_wa_intake_json(503, ['ok' => false, 'error' => 'Intake token not configured on MIS']);
}

$provided = trim((string) ($_SERVER['HTTP_X_MIS_INTAKE_TOKEN'] ?? ''));
if ($provided === '') {
    $auth = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (stripos($auth, 'Bearer ') === 0) {
        $provided = trim(substr($auth, 7));
    }
}
if ($provided === '' || !hash_equals($expected, $provided)) {
    pcvc_wa_intake_json(401, ['ok' => false, 'error' => 'Unauthorized']);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    pcvc_wa_intake_json(200, [
        'ok' => true,
        'gemini_configured' => pcvc_docvision_is_configured(),
        'gemini_model' => pcvc_docvision_model(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pcvc_wa_intake_json(405, ['ok' => false, 'error' => 'Method not allowed']);
}

pcvc_wa_intake_ensure_log_table($conn);

// Parse multipart or JSON
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isJson = str_contains($contentType, 'application/json');
$input = $isJson ? (json_decode((string) file_get_contents('php://input'), true) ?: []) : $_POST;

$phone = trim((string) ($input['phone'] ?? ''));
$email = trim((string) ($input['email'] ?? ''));
$caption = trim((string) ($input['caption'] ?? ''));
$sourceMsgId = trim((string) ($input['source_message_id'] ?? ''));
$overrideDocKey = strtolower(trim((string) ($input['override_doc_key'] ?? '')));

if ($phone === '' && $email === '') {
    pcvc_wa_intake_json(422, ['ok' => false, 'error' => 'phone or email is required']);
}

// Idempotency check if source_message_id already succeeded
if ($sourceMsgId !== '' && $overrideDocKey === '') {
    $stDup = $conn->prepare("SELECT * FROM whatsapp_document_intake_log WHERE source_message_id = ? AND status = 'saved' LIMIT 1");
    if ($stDup) {
        $stDup->bind_param('s', $sourceMsgId);
        $stDup->execute();
        $dup = $stDup->get_result()->fetch_assoc();
        $stDup->close();
        if ($dup) {
            $types = pcvc_app_document_types();
            $dk = (string) ($dup['doc_key'] ?? '');
            pcvc_wa_intake_json(200, [
                'ok' => true,
                'duplicate' => true,
                'saved' => true,
                'application_id' => $dup['student_application_id'] ? (int) $dup['student_application_id'] : null,
                'self_registration_id' => $dup['self_registration_id'] ? (int) $dup['self_registration_id'] : null,
                'doc_key' => $dk,
                'doc_label' => $types[$dk]['label'] ?? $dk,
                'confidence' => (float) ($dup['confidence'] ?? 0),
                'reason' => (string) ($dup['reason'] ?? ''),
                'saved_path' => (string) ($dup['saved_path'] ?? ''),
            ]);
        }
    }
}

// Extract uploaded file into a temp path
$tmpPath = '';
$cleanupTmp = false;
$origFilename = trim((string) ($input['filename'] ?? ''));
$mimeType = trim((string) ($input['mime_type'] ?? ''));

if (!$isJson && isset($_FILES['file']) && is_array($_FILES['file'])) {
    $f = $_FILES['file'];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        pcvc_wa_intake_json(422, ['ok' => false, 'error' => 'File upload error code ' . (int) ($f['error'] ?? -1)]);
    }
    $tmpPath = (string) ($f['tmp_name'] ?? '');
    if ($origFilename === '') {
        $origFilename = (string) ($f['name'] ?? 'document');
    }
    if ($mimeType === '') {
        $mimeType = (string) ($f['type'] ?? '');
    }
} elseif (!empty($input['file_base64']) && is_string($input['file_base64'])) {
    $decoded = base64_decode($input['file_base64'], true);
    if ($decoded === false || $decoded === '') {
        pcvc_wa_intake_json(422, ['ok' => false, 'error' => 'Invalid file_base64']);
    }
    $tmpPath = tempnam(sys_get_temp_dir(), 'pcvc_wa_');
    if ($tmpPath === false || file_put_contents($tmpPath, $decoded) === false) {
        pcvc_wa_intake_json(500, ['ok' => false, 'error' => 'Could not write temp file']);
    }
    $cleanupTmp = true;
} else {
    pcvc_wa_intake_json(422, ['ok' => false, 'error' => 'Missing file upload or file_base64']);
}

if (@filesize($tmpPath) > 15 * 1024 * 1024) {
    if ($cleanupTmp) {
        @unlink($tmpPath);
    }
    pcvc_wa_intake_json(422, ['ok' => false, 'error' => 'File exceeds 15 MB limit']);
}

if ($mimeType === '' && function_exists('mime_content_type')) {
    $detected = @mime_content_type($tmpPath);
    if (is_string($detected) && $detected !== '') {
        $mimeType = $detected;
    }
}

$logAttempt = static function (
    mysqli $conn,
    string $sourceMsgId,
    string $phone,
    string $email,
    ?int $appId,
    ?int $srId,
    string $origFilename,
    string $mimeType,
    string $docKey,
    float $conf,
    string $reason,
    string $savedPath,
    string $status
): void {
    $st = $conn->prepare(
        "INSERT INTO whatsapp_document_intake_log
         (source_message_id, phone, email, student_application_id, self_registration_id, original_filename, mime_type, doc_key, confidence, reason, saved_path, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if ($st) {
        $reasonClip = substr($reason, 0, 500);
        $st->bind_param(
            'sssiisssdsss',
            $sourceMsgId,
            $phone,
            $email,
            $appId,
            $srId,
            $origFilename,
            $mimeType,
            $docKey,
            $conf,
            $reasonClip,
            $savedPath,
            $status
        );
        $st->execute();
        $st->close();
    }
};

// 1) Find student
$match = pcvc_wa_intake_find_student($conn, $phone, $email);
$appRow = $match['app'];
$selfRegRow = $match['self_reg'];
$appId = $appRow ? (int) $appRow['id'] : null;
$srId = $selfRegRow ? (int) $selfRegRow['id'] : null;

if (!$appRow && !$selfRegRow) {
    if ($cleanupTmp) {
        @unlink($tmpPath);
    }
    $logAttempt($conn, $sourceMsgId, $phone, $email, null, null, $origFilename, $mimeType, '', 0.0, 'No matching student found', '', 'student_not_found');
    pcvc_wa_intake_json(200, [
        'ok' => false,
        'matched' => false,
        'saved' => false,
        'error' => 'No matching student application or self-registration found for this phone/email.',
    ]);
}

$missingKeys = $appRow ? pcvc_wa_intake_missing_app_keys($appRow) : [];

// 2) Classify document via cPanel's Gemini API key (unless overridden)
if ($overrideDocKey !== '' && pcvc_app_document_type($overrideDocKey) !== null) {
    $docKey = $overrideDocKey;
    $confidence = 1.0;
    $reason = 'Manual document type override';
} else {
    $cls = pcvc_wa_intake_classify_with_gemini($tmpPath, $mimeType, $origFilename, $caption, $missingKeys);
    if (!$cls['ok']) {
        if ($cleanupTmp) {
            @unlink($tmpPath);
        }
        $errMsg = (string) ($cls['error'] ?? 'Gemini classification failed');
        $logAttempt($conn, $sourceMsgId, $phone, $email, $appId, $srId, $origFilename, $mimeType, 'unknown', 0.0, $errMsg, '', 'gemini_error');
        pcvc_wa_intake_json(200, [
            'ok' => false,
            'matched' => true,
            'saved' => false,
            'student_name' => $match['student_name'],
            'application_id' => $appId,
            'self_registration_id' => $srId,
            'error' => $errMsg,
        ]);
    }
    $docKey = $cls['doc_key'];
    $confidence = $cls['confidence'];
    $reason = $cls['reason'];
}

if ($docKey === 'unknown' || $confidence < 0.50 || pcvc_app_document_type($docKey) === null) {
    if ($cleanupTmp) {
        @unlink($tmpPath);
    }
    $logAttempt($conn, $sourceMsgId, $phone, $email, $appId, $srId, $origFilename, $mimeType, $docKey, $confidence, $reason, '', 'unclassified');
    pcvc_wa_intake_json(200, [
        'ok' => false,
        'matched' => true,
        'saved' => false,
        'student_name' => $match['student_name'],
        'application_id' => $appId,
        'self_registration_id' => $srId,
        'doc_key' => $docKey,
        'confidence' => $confidence,
        'reason' => $reason,
        'error' => 'Attachment was not recognized as a required application document.',
    ]);
}

// 3) Save document to student_applications and/or self_registrations
$saveRes = pcvc_wa_intake_save_document($conn, $appRow, $selfRegRow, $docKey, $tmpPath, $origFilename, $mimeType);
if ($cleanupTmp) {
    @unlink($tmpPath);
}

$types = pcvc_app_document_types();
$docLabel = $types[$docKey]['label'] ?? $docKey;

if (!$saveRes['ok']) {
    $errMsg = (string) ($saveRes['error'] ?? 'Failed to save document');
    $logAttempt($conn, $sourceMsgId, $phone, $email, $appId, $srId, $origFilename, $mimeType, $docKey, $confidence, $errMsg, '', 'save_error');
    pcvc_wa_intake_json(500, [
        'ok' => false,
        'matched' => true,
        'saved' => false,
        'doc_key' => $docKey,
        'doc_label' => $docLabel,
        'error' => $errMsg,
    ]);
}

$logAttempt($conn, $sourceMsgId, $phone, $email, $appId, $srId, $origFilename, $mimeType, $docKey, $confidence, $reason, $saveRes['saved_path'], 'saved');

$staffNotify = pcvc_wa_intake_notify_staff([
    'student_name' => $match['student_name'],
    'student_email' => $match['student_email'],
    'student_phone' => $phone,
    'application_id' => $appId,
    'self_registration_id' => $srId,
    'doc_key' => $docKey,
    'doc_label' => $docLabel,
    'original_filename' => $origFilename,
    'confidence' => $confidence,
    'reason' => $reason,
    'saved_path' => $saveRes['saved_path'],
    'remaining_missing' => $saveRes['remaining_missing'],
]);

pcvc_wa_intake_json(200, [
    'ok' => true,
    'matched' => true,
    'saved' => true,
    'student_name' => $match['student_name'],
    'student_email' => $match['student_email'],
    'application_id' => $appId,
    'self_registration_id' => $srId,
    'doc_key' => $docKey,
    'doc_label' => $docLabel,
    'confidence' => $confidence,
    'reason' => $reason,
    'saved_path' => $saveRes['saved_path'],
    'saved_self_reg_path' => $saveRes['saved_self_reg_path'],
    'remaining_missing_docs' => $saveRes['remaining_missing'],
    'staff_notifications' => $staffNotify,
]);
