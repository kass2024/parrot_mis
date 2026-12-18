<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers/edu_mandate_uploads.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['message' => 'Use the application form to upload documents.']);
    exit;
}

session_name('EDU_MANDATE_FORM');
session_start();
$token = $_SESSION['edu_mandate_token'] ?? '';
$postedToken = $_POST['token'] ?? null;
$batch = $_POST['batch'] ?? null;
$id = $_POST['id'] ?? null;
if ($token === '' || !is_string($postedToken) || !hash_equals($token, $postedToken)
    || !edu_mandate_upload_key($batch) || !edu_mandate_upload_key($id)) {
    http_response_code(403);
    echo json_encode(['message' => 'Reload the application form to continue uploading.']);
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require_once __DIR__ . '/db.php';
    $owner = edu_mandate_upload_owner($token, $batch);
    $action = $_POST['action'] ?? '';
    if ($action === 'remove') {
        edu_mandate_remove_pending_uploads($conn, $owner, $id);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
    } elseif ($action === 'upload' && is_string($_POST['kind'] ?? null) && isset(EDU_MANDATE_DOCUMENTS[$_POST['kind']])) {
        $uploaded = edu_mandate_stage_upload($conn, $owner, $id, $_POST['kind'], $_FILES['file'] ?? []);
        echo json_encode(['ok' => true, 'id' => $uploaded['id'], 'name' => $uploaded['display_name']], JSON_THROW_ON_ERROR);
    } else {
        throw new InvalidArgumentException('Choose a supported document category.');
    }
} catch (InvalidArgumentException $error) {
    http_response_code(422);
    echo json_encode(['message' => $error->getMessage()]);
} catch (Throwable $error) {
    http_response_code(503);
    error_log('EDU Mandate live upload failed (' . $error->getCode() . ')');
    echo json_encode(['message' => 'The file could not be saved. Try again.']);
}
