<?php
declare(strict_types=1);

/**
 * Company MIS endpoint: accept transferred student applications from HQ.
 * Auth: Bearer / X-PCVC-Transfer-Token matching HQ_TRANSFER_IMPORT_TOKEN in .env
 *        or logs/hq_transfer_import_token.txt
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../db.php';
if (is_file(__DIR__ . '/../helpers/env_load.php')) {
    require_once __DIR__ . '/../helpers/env_load.php';
}

function pcvc_hq_import_expected_token(): string
{
    $token = '';
    if (function_exists('xander_env_get')) {
        $token = trim((string) xander_env_get('HQ_TRANSFER_IMPORT_TOKEN'));
        $token = trim($token, "\"'");
    }
    if ($token === '' && is_file(__DIR__ . '/../logs/hq_transfer_import_token.txt')) {
        $token = trim((string) file_get_contents(__DIR__ . '/../logs/hq_transfer_import_token.txt'));
    }
    return $token;
}

function pcvc_hq_import_sql_value(mysqli $conn, $v): string
{
    if ($v === null) {
        return 'NULL';
    }
    if (is_bool($v)) {
        return $v ? '1' : '0';
    }
    if (is_int($v) || is_float($v)) {
        return (string) $v;
    }
    return "'" . $conn->real_escape_string((string) $v) . "'";
}

/**
 * @param array<string,mixed> $row
 */
function pcvc_hq_import_upsert(mysqli $conn, string $table, array $row, array $prefer = []): bool
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }
    $colsRes = $conn->query('SHOW COLUMNS FROM `' . $table . '`');
    if (!$colsRes) {
        return false;
    }
    $allowed = [];
    while ($c = $colsRes->fetch_assoc()) {
        $allowed[strtolower((string) $c['Field'])] = (string) $c['Field'];
    }
    $data = [];
    foreach ($row as $k => $v) {
        $lk = strtolower((string) $k);
        if (!isset($allowed[$lk])) {
            continue;
        }
        $data[$allowed[$lk]] = $v;
    }
    if ($data === []) {
        return false;
    }
    foreach ($prefer as $pk => $pv) {
        if (isset($allowed[strtolower($pk)])) {
            $data[$allowed[strtolower($pk)]] = $pv;
        }
    }
    $cols = array_keys($data);
    $vals = [];
    foreach ($cols as $col) {
        $vals[] = pcvc_hq_import_sql_value($conn, $data[$col]);
    }
    $updates = [];
    foreach ($cols as $col) {
        if (strtolower($col) === 'id') {
            continue;
        }
        $updates[] = '`' . $col . '`=VALUES(`' . $col . '`)';
    }
    $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ')';
    if ($updates !== []) {
        $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(',', $updates);
    }
    return (bool) $conn->query($sql);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

$expected = pcvc_hq_import_expected_token();
if ($expected === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Import token not configured on company MIS.']);
    exit;
}

$provided = '';
$hdr = $_SERVER['HTTP_X_PCVC_TRANSFER_TOKEN'] ?? '';
if (is_string($hdr) && $hdr !== '') {
    $provided = trim($hdr);
}
if ($provided === '') {
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
        $provided = trim($m[1]);
    }
}
if ($provided === '' || !hash_equals($expected, $provided)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode((string) $raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON payload']);
    exit;
}

$destEmail = strtolower(trim((string) ($payload['destination_email'] ?? '')));
$localAssignee = 0;
if ($destEmail !== '') {
    $st = $conn->prepare('SELECT id FROM admins WHERE LOWER(TRIM(email)) = ? ORDER BY id ASC LIMIT 1');
    if ($st) {
        $st->bind_param('s', $destEmail);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        $localAssignee = (int) ($row['id'] ?? 0);
    }
}
if ($localAssignee < 1) {
    $r = $conn->query("SELECT id FROM admins WHERE LOWER(TRIM(COALESCE(role,''))) LIKE '%superadmin%' ORDER BY id ASC LIMIT 1");
    $localAssignee = $r && ($row = $r->fetch_assoc()) ? (int) $row['id'] : 1;
}

$imported = 0;
$appIds = [];
foreach (($payload['apps'] ?? []) as $app) {
    if (!is_array($app)) {
        continue;
    }
    if (pcvc_hq_import_upsert($conn, 'student_applications', $app, ['assigned_to_admin_id' => $localAssignee])) {
        $imported++;
        $aid = (int) ($app['id'] ?? 0);
        if ($aid > 0) {
            $appIds[] = $aid;
        }
    }
}

$choicesSynced = 0;
$chk = $conn->query("SHOW TABLES LIKE 'application_study_choices'");
if ($chk && $chk->num_rows > 0 && $appIds !== []) {
    $conn->query('DELETE FROM application_study_choices WHERE application_id IN (' . implode(',', array_map('intval', $appIds)) . ')');
    foreach (($payload['study_choices'] ?? []) as $choice) {
        if (!is_array($choice)) {
            continue;
        }
        unset($choice['id']);
        if (pcvc_hq_import_upsert($conn, 'application_study_choices', $choice)) {
            $choicesSynced++;
        }
    }
}

$filesSaved = 0;
$root = dirname(__DIR__);
foreach (($payload['files_b64'] ?? []) as $rel => $b64) {
    if (!is_string($rel) || !is_string($b64) || $b64 === '') {
        continue;
    }
    $rel = str_replace('\\', '/', ltrim($rel, '/'));
    if ($rel === '' || str_contains($rel, '..') || !str_starts_with($rel, 'uploads/')) {
        continue;
    }
    $bin = base64_decode($b64, true);
    if ($bin === false) {
        continue;
    }
    $abs = $root . '/' . $rel;
    $dir = dirname($abs);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (@file_put_contents($abs, $bin) !== false) {
        $filesSaved++;
    }
}

echo json_encode([
    'ok' => true,
    'imported' => $imported,
    'study_choices' => $choicesSynced,
    'files_saved' => $filesSaved,
    'assignee' => $localAssignee,
], JSON_UNESCAPED_SLASHES);
