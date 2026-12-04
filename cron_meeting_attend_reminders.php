<?php
declare(strict_types=1);

/**
 * Continuous meeting-attend reminders (email + WhatsApp).
 *
 * CLI:  php cron_meeting_attend_reminders.php
 * HTTP: /cron_meeting_attend_reminders.php?key=YOUR_KEY
 * Soft ping from the management UI: ?ping=1 (staff session)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/env_load.php';
require_once __DIR__ . '/helpers/meeting_attend.php';
require_once __DIR__ . '/includes/company_branding.php';

xander_load_env_file();
meeting_attend_ensure_schema($conn);

$isCli = PHP_SAPI === 'cli';
$ping = !$isCli && isset($_GET['ping']);
$force = $isCli && in_array('--force', $argv ?? [], true);

if (!$isCli) {
    $key = trim((string) ($_GET['key'] ?? ''));
    $expected = trim((string) xander_env_get('MEETING_ATTEND_CRON_KEY'));
    if ($expected === '') {
        $expected = trim((string) xander_env_get('CRON_NOTIFY_KEY'));
    }
    $authorized = false;
    if ($key !== '' && $expected !== '' && hash_equals($expected, $key)) {
        $authorized = true;
    }
    if ($ping) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!empty($_SESSION['id']) || !empty($_SESSION['admin_id'])) {
            $authorized = true;
        }
    }
    if (!$authorized) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }
}

$result = meeting_attend_process_due($conn, $force);
$payload = [
    'ok' => true,
    'meetings' => (int) $result['meetings'],
    'emails' => (int) $result['emails'],
    'whatsapp' => (int) $result['whatsapp'],
    'at' => gmdate('c'),
];

if ($isCli) {
    echo json_encode($payload, JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload);
