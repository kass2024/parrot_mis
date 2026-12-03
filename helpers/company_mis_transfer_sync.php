<?php
declare(strict_types=1);

/**
 * Push transferred student applications from HQ into an independent company MIS database.
 */

require_once __DIR__ . '/company_mis_instances.php';

/**
 * @return array<string,mixed>|null
 */
function pcvc_company_mis_by_linked_admin(mysqli $conn, int $linkedAdminId): ?array
{
    $linkedAdminId = max(0, $linkedAdminId);
    if ($linkedAdminId < 1) {
        return null;
    }
    pcvc_company_mis_ensure_schema($conn);
    $st = $conn->prepare(
        "SELECT * FROM company_mis_instances
         WHERE linked_admin_id = ? AND status = 'active'
         ORDER BY id ASC LIMIT 1"
    );
    if (!$st) {
        return null;
    }
    $st->bind_param('i', $linkedAdminId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return $row ?: null;
}

/**
 * Collect upload-relative paths from common document columns.
 *
 * @param array<string,mixed> $row
 * @return list<string>
 */
function pcvc_company_mis_extract_upload_paths(array $row): array
{
    $cols = [
        'degree_transcripts',
        'high_school_degree',
        'valid_passport',
        'recommendation_letters',
        'personal_statement',
        'cv_resume',
        'english_certificate',
        'birth_certificate',
        'payment_proof',
        'form_url',
        'signed_application_form',
    ];
    $paths = [];
    foreach ($cols as $col) {
        if (!array_key_exists($col, $row) || $row[$col] === null || $row[$col] === '') {
            continue;
        }
        $raw = $row[$col];
        if (is_string($raw) && (str_starts_with(trim($raw), '[') || str_starts_with(trim($raw), '{'))) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                array_walk_recursive($decoded, static function ($v) use (&$paths): void {
                    if (is_string($v) && trim($v) !== '') {
                        $paths[] = str_replace('\\', '/', trim($v));
                    }
                });
                continue;
            }
        }
        if (is_string($raw)) {
            $paths[] = str_replace('\\', '/', trim($raw));
        }
    }
    $out = [];
    foreach ($paths as $p) {
        $p = ltrim($p, '/');
        if ($p === '' || str_contains($p, '..')) {
            continue;
        }
        if (!str_starts_with($p, 'uploads/') && !str_starts_with($p, 'upload/')) {
            // Allow bare filenames under uploads/
            if (!preg_match('/\.(pdf|png|jpe?g|webp|doc|docx|zip)$/i', $p)) {
                continue;
            }
            $p = 'uploads/' . basename($p);
        }
        $out[$p] = true;
    }

    return array_keys($out);
}

/**
 * Build export payload for one or more applications.
 *
 * @param list<int> $applicationIds
 * @return array{ok:bool,error?:string,apps?:list<array<string,mixed>>,study_choices?:list<array<string,mixed>>,files?:list<string>,destination_email?:string}
 */
function pcvc_company_mis_build_transfer_payload(mysqli $conn, array $applicationIds, string $destinationEmail = ''): array
{
    $ids = [];
    foreach ($applicationIds as $raw) {
        $id = (int) $raw;
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    if ($ids === []) {
        return ['ok' => false, 'error' => 'No applications to sync.'];
    }

    $in = implode(',', $ids);
    $apps = [];
    $files = [];
    $res = $conn->query('SELECT * FROM student_applications WHERE id IN (' . $in . ')');
    if (!$res) {
        return ['ok' => false, 'error' => 'Could not load applications for sync.'];
    }
    while ($row = $res->fetch_assoc()) {
        $apps[] = $row;
        foreach (pcvc_company_mis_extract_upload_paths($row) as $path) {
            $files[$path] = true;
        }
    }
    if ($apps === []) {
        return ['ok' => false, 'error' => 'Applications not found on HQ.'];
    }

    $choices = [];
    $chk = $conn->query("SHOW TABLES LIKE 'application_study_choices'");
    if ($chk && $chk->num_rows > 0) {
        $cres = $conn->query('SELECT * FROM application_study_choices WHERE application_id IN (' . $in . ')');
        if ($cres) {
            while ($crow = $cres->fetch_assoc()) {
                $choices[] = $crow;
            }
        }
    }

    return [
        'ok' => true,
        'apps' => $apps,
        'study_choices' => $choices,
        'files' => array_keys($files),
        'destination_email' => strtolower(trim($destinationEmail)),
    ];
}

/**
 * Prefer HTTPS import API on the company MIS; fall back to SSH/paramiko.
 *
 * @param array<string,mixed> $instance
 * @param array{apps:list<array<string,mixed>>,study_choices:list<array<string,mixed>>,files:list<string>,destination_email:string} $payload
 * @return array{ok:bool,error:string,imported:int,files_copied:int,raw?:string}
 */
function pcvc_company_mis_push_payload(array $instance, array $payload, string $hqRoot): array
{
    $http = pcvc_company_mis_push_payload_http($instance, $payload, $hqRoot);
    if (!empty($http['ok'])) {
        return $http;
    }
    $ssh = pcvc_company_mis_push_payload_ssh($instance, $payload, $hqRoot);
    if (!empty($ssh['ok'])) {
        return $ssh;
    }
    $errHttp = trim((string) ($http['error'] ?? ''));
    $errSsh = trim((string) ($ssh['error'] ?? ''));
    return [
        'ok' => false,
        'error' => trim($errHttp . ($errHttp !== '' && $errSsh !== '' ? ' | ' : '') . $errSsh) ?: 'Company MIS sync failed.',
        'imported' => 0,
        'files_copied' => 0,
        'raw' => (string) (($http['raw'] ?? '') . "\n" . ($ssh['raw'] ?? '')),
    ];
}

/**
 * @param array<string,mixed> $instance
 * @param array{apps:list<array<string,mixed>>,study_choices:list<array<string,mixed>>,files:list<string>,destination_email:string} $payload
 * @return array{ok:bool,error:string,imported:int,files_copied:int,raw?:string}
 */
function pcvc_company_mis_push_payload_http(array $instance, array $payload, string $hqRoot): array
{
    $out = ['ok' => false, 'error' => '', 'imported' => 0, 'files_copied' => 0];
    $base = rtrim(trim((string) ($instance['public_url'] ?? '')), '/');
    $slug = (string) ($instance['slug'] ?? '');
    $token = pcvc_company_mis_get_import_token($slug);
    if ($base === '' || $token === '') {
        $out['error'] = 'Company MIS import URL/token not configured.';
        return $out;
    }
    $hqRoot = rtrim(str_replace('\\', '/', $hqRoot), '/');
    $filesB64 = [];
    foreach (($payload['files'] ?? []) as $rel) {
        $rel = str_replace('\\', '/', ltrim((string) $rel, '/'));
        if ($rel === '' || !str_starts_with($rel, 'uploads/')) {
            continue;
        }
        $abs = $hqRoot . '/' . $rel;
        if (!is_file($abs) || filesize($abs) > 12 * 1024 * 1024) {
            continue;
        }
        $bin = file_get_contents($abs);
        if ($bin === false) {
            continue;
        }
        $filesB64[$rel] = base64_encode($bin);
    }
    $body = json_encode([
        'destination_email' => (string) ($payload['destination_email'] ?? ''),
        'apps' => $payload['apps'] ?? [],
        'study_choices' => $payload['study_choices'] ?? [],
        'files_b64' => $filesB64,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        $out['error'] = 'Could not encode import payload.';
        return $out;
    }
    $url = $base . '/api/hq_application_import.php';
    $ch = curl_init($url);
    if ($ch === false) {
        $out['error'] = 'curl init failed.';
        return $out;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-PCVC-Transfer-Token: ' . $token,
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $raw = (string) curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errno !== 0) {
        $out['error'] = 'HTTP sync failed: ' . $err;
        $out['raw'] = $raw;
        return $out;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || empty($decoded['ok'])) {
        $out['error'] = is_array($decoded)
            ? (string) ($decoded['error'] ?? ('HTTP ' . $status))
            : ('HTTP ' . $status . ' invalid response');
        $out['raw'] = $raw;
        return $out;
    }
    $out['ok'] = true;
    $out['imported'] = (int) ($decoded['imported'] ?? 0);
    $out['files_copied'] = (int) ($decoded['files_saved'] ?? count($filesB64));
    return $out;
}

/**
 * Python + paramiko push of payload/files into a company MIS install.
 *
 * @param array<string,mixed> $instance
 * @param array{apps:list<array<string,mixed>>,study_choices:list<array<string,mixed>>,files:list<string>,destination_email:string} $payload
 * @return array{ok:bool,error:string,imported:int,files_copied:int,raw?:string}
 */
function pcvc_company_mis_push_payload_ssh(array $instance, array $payload, string $hqRoot): array
{
    $out = ['ok' => false, 'error' => '', 'imported' => 0, 'files_copied' => 0];
    $host = trim((string) ($instance['ssh_host'] ?? ''));
    $user = trim((string) ($instance['ssh_user'] ?? ''));
    $port = (int) ($instance['ssh_port'] ?? 22);
    $remotePath = rtrim(trim((string) ($instance['remote_path'] ?? '')), '/');
    $slug = (string) ($instance['slug'] ?? '');
    $password = pcvc_company_mis_get_password($slug);
    if ($host === '' || $user === '' || $password === '' || $remotePath === '') {
        $out['error'] = 'Company MIS SSH settings or password are incomplete.';
        return $out;
    }

    $hqRoot = rtrim(str_replace('\\', '/', $hqRoot), '/');
    $tmpDir = sys_get_temp_dir() . '/pcvc_mis_sync_' . bin2hex(random_bytes(4));
    if (!@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
        $out['error'] = 'Could not create temp sync folder.';
        return $out;
    }

    $payloadFile = $tmpDir . '/payload.json';
    $importerFile = $tmpDir . '/import_payload.php';
    $pyFile = $tmpDir . '/push.py';
    $json = json_encode(
        [
            'destination_email' => (string) ($payload['destination_email'] ?? ''),
            'apps' => $payload['apps'] ?? [],
            'study_choices' => $payload['study_choices'] ?? [],
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if ($json === false || file_put_contents($payloadFile, $json) === false) {
        $out['error'] = 'Could not write sync payload.';
        return $out;
    }

    $importer = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1] ?? '';
$payloadPath = $argv[2] ?? '';
if ($root === '' || $payloadPath === '' || !is_file($root . '/db.php') || !is_file($payloadPath)) {
    fwrite(STDERR, "bad_args\n");
    exit(1);
}
require $root . '/db.php';
$payload = json_decode((string) file_get_contents($payloadPath), true);
if (!is_array($payload)) {
    fwrite(STDERR, "bad_payload\n");
    exit(1);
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
    $r = $conn->query("SELECT id FROM admins WHERE LOWER(TRIM(role)) LIKE '%superadmin%' ORDER BY id ASC LIMIT 1");
    $localAssignee = $r && ($row = $r->fetch_assoc()) ? (int) $row['id'] : 1;
}

function pcvc_mis_sql_value(mysqli $conn, $v): string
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

function pcvc_mis_upsert_row(mysqli $conn, string $table, array $row, array $preferCols = []): bool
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
    if ($table === 'student_applications' && array_key_exists('assigned_to_admin_id', $preferCols)) {
        $data['assigned_to_admin_id'] = $preferCols['assigned_to_admin_id'];
    }
    $cols = array_keys($data);
    $colSql = '`' . implode('`,`', $cols) . '`';
    $valsSql = [];
    foreach ($cols as $col) {
        $valsSql[] = pcvc_mis_sql_value($conn, $data[$col]);
    }
    $updates = [];
    foreach ($cols as $col) {
        if (strtolower($col) === 'id') {
            continue;
        }
        $updates[] = '`' . $col . '`=VALUES(`' . $col . '`)';
    }
    $sql = 'INSERT INTO `' . $table . '` (' . $colSql . ') VALUES (' . implode(',', $valsSql) . ')';
    if ($updates !== []) {
        $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(',', $updates);
    }
    return (bool) $conn->query($sql);
}

$imported = 0;
$appIds = [];
foreach (($payload['apps'] ?? []) as $app) {
    if (!is_array($app)) {
        continue;
    }
    if (pcvc_mis_upsert_row($conn, 'student_applications', $app, ['assigned_to_admin_id' => $localAssignee])) {
        $imported++;
        $aid = (int) ($app['id'] ?? 0);
        if ($aid > 0) {
            $appIds[] = $aid;
        }
    }
}

$chk = $conn->query("SHOW TABLES LIKE 'application_study_choices'");
if ($chk && $chk->num_rows > 0 && $appIds !== []) {
    $conn->query('DELETE FROM application_study_choices WHERE application_id IN (' . implode(',', array_map('intval', $appIds)) . ')');
    foreach (($payload['study_choices'] ?? []) as $choice) {
        if (!is_array($choice)) {
            continue;
        }
        unset($choice['id']);
        pcvc_mis_upsert_row($conn, 'application_study_choices', $choice);
    }
}

echo json_encode(['ok' => true, 'imported' => $imported, 'assignee' => $localAssignee], JSON_UNESCAPED_SLASHES);
PHP;
    file_put_contents($importerFile, $importer);

    $filesList = [];
    foreach (($payload['files'] ?? []) as $rel) {
        $rel = str_replace('\\', '/', (string) $rel);
        $rel = ltrim($rel, '/');
        $abs = $hqRoot . '/' . $rel;
        if (is_file($abs)) {
            $filesList[] = $rel;
        }
    }
    $filesManifest = $tmpDir . '/files.json';
    file_put_contents($filesManifest, json_encode($filesList, JSON_UNESCAPED_SLASHES));

    $py = <<<'PY'
import json, os, sys
import paramiko

host, port, user, password, remote_path, tmp_dir, hq_root = sys.argv[1:8]
port = int(port)
payload_local = os.path.join(tmp_dir, "payload.json")
importer_local = os.path.join(tmp_dir, "import_payload.php")
files_manifest = os.path.join(tmp_dir, "files.json")
files = json.load(open(files_manifest, "r", encoding="utf-8"))

client = paramiko.SSHClient()
client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
client.connect(host, port=port, username=user, password=password, timeout=40)
sftp = client.open_sftp()

remote_tmp = remote_path.rstrip("/") + "/tmp_mis_transfer_sync"
try:
    sftp.mkdir(remote_tmp)
except IOError:
    pass

remote_payload = remote_tmp + "/payload.json"
remote_importer = remote_tmp + "/import_payload.php"
sftp.put(payload_local, remote_payload)
sftp.put(importer_local, remote_importer)

copied = 0
for rel in files:
    local = os.path.join(hq_root, rel.replace("/", os.sep))
    if not os.path.isfile(local):
        continue
    remote = remote_path.rstrip("/") + "/" + rel.replace("\\", "/")
    # ensure dirs
    parts = remote.split("/")[:-1]
    cur = ""
    for p in parts:
        if p == "":
            cur = "/"
            continue
        cur = (cur.rstrip("/") + "/" + p) if cur != "/" else "/" + p
        try:
            sftp.stat(cur)
        except IOError:
            try:
                sftp.mkdir(cur)
            except IOError:
                pass
    sftp.put(local, remote)
    copied += 1

cmd = "php %s %s %s; rm -rf %s" % (
    remote_importer.replace("'", "'\\''"),
    remote_path.replace("'", "'\\''"),
    remote_payload.replace("'", "'\\''"),
    remote_tmp.replace("'", "'\\''"),
)
_, stdout, stderr = client.exec_command(cmd, timeout=180)
out = stdout.read().decode("utf-8", "replace").strip()
err = stderr.read().decode("utf-8", "replace").strip()
sftp.close()
client.close()
print(json.dumps({"out": out, "err": err, "files_copied": copied}))
PY;
    file_put_contents($pyFile, $py);

    $cmd = 'py -3 ' . escapeshellarg($pyFile) . ' '
        . escapeshellarg($host) . ' '
        . escapeshellarg((string) ($port > 0 ? $port : 22)) . ' '
        . escapeshellarg($user) . ' '
        . escapeshellarg($password) . ' '
        . escapeshellarg($remotePath) . ' '
        . escapeshellarg($tmpDir) . ' '
        . escapeshellarg($hqRoot);
    $rawLines = [];
    $code = 0;
    @exec($cmd, $rawLines, $code);
    $raw = trim(implode("\n", $rawLines));

    // cleanup temp
    foreach ([$payloadFile, $importerFile, $pyFile, $filesManifest] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        $out['error'] = 'Company MIS sync failed (no response).';
        $out['raw'] = $raw;
        return $out;
    }
    $importOut = trim((string) ($decoded['out'] ?? ''));
    $importErr = trim((string) ($decoded['err'] ?? ''));
    $filesCopied = (int) ($decoded['files_copied'] ?? 0);
    $importJson = json_decode($importOut, true);
    if (!is_array($importJson) || empty($importJson['ok'])) {
        $out['error'] = $importErr !== '' ? $importErr : ($importOut !== '' ? $importOut : 'Remote import failed.');
        $out['raw'] = $raw;
        $out['files_copied'] = $filesCopied;
        return $out;
    }

    $out['ok'] = true;
    $out['imported'] = (int) ($importJson['imported'] ?? 0);
    $out['files_copied'] = $filesCopied;
    return $out;
}

/**
 * Sync transferred applications to the independent MIS linked to $destinationAdminId.
 *
 * @param list<int> $applicationIds
 * @return array{ok:bool,error:string,imported:int,files_copied:int,skipped?:bool}
 */
function pcvc_company_mis_sync_transferred_apps(
    mysqli $conn,
    array $applicationIds,
    int $destinationAdminId,
    string $destinationEmail = ''
): array {
    $instance = pcvc_company_mis_by_linked_admin($conn, $destinationAdminId);
    if (!$instance) {
        return ['ok' => true, 'error' => '', 'imported' => 0, 'files_copied' => 0, 'skipped' => true];
    }
    $payload = pcvc_company_mis_build_transfer_payload($conn, $applicationIds, $destinationEmail);
    if (empty($payload['ok'])) {
        return [
            'ok' => false,
            'error' => (string) ($payload['error'] ?? 'Payload build failed.'),
            'imported' => 0,
            'files_copied' => 0,
        ];
    }
    $hqRoot = dirname(__DIR__);
    return pcvc_company_mis_push_payload($instance, $payload, $hqRoot);
}
