<?php
declare(strict_types=1);

/** Receives StudyBridge alerts. Set STUDYBRIDGE_ALERT_SECRET in .env; unsigned calls are refused. */

require_once __DIR__ . '/helpers/env_load.php';

$reply = static function (int $status, string $text): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    exit(json_encode(['status' => $text]));
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $reply(405, 'POST only');
}
$raw = (string) file_get_contents('php://input', false, null, 0, 1_000_001);
if (strlen($raw) > 1_000_000) {
    $reply(413, 'too large');
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/study_bridge.php';

$secret = sb_env('STUDYBRIDGE_ALERT_SECRET');
if ($secret === '') {
    $reply(503, 'alerts not configured'); // StudyBridge retries for 24 hours
}
if (!sb_alert_signature_ok($raw, (string) ($_SERVER['HTTP_X_STUDYBRIDGE_SIGNATURE'] ?? ''), $secret)) {
    $reply(400, 'bad signature');
}
$alert = json_decode($raw, true);
if (!is_array($alert)) {
    $reply(400, 'bad JSON');
}
try {
    $reply(200, sb_handle_alert($conn, $alert) ? 'saved' : 'already handled');
} catch (InvalidArgumentException $error) {
    $reply(400, 'bad alert');
} catch (Throwable $error) {
    error_log('StudyBridge alert failed: ' . $error->getMessage());
    $reply(500, 'retry');
}
