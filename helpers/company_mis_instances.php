<?php
declare(strict_types=1);

/**
 * Remote / subdomain company MIS instances monitored from HQ Companies Management.
 * SSH passwords live only in logs/company_mis_secrets.json (gitignored).
 */

function pcvc_company_mis_secrets_path(): string
{
    return dirname(__DIR__) . '/logs/company_mis_secrets.json';
}

function pcvc_company_mis_ensure_schema(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS company_mis_instances (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            slug VARCHAR(64) NOT NULL,
            company_name VARCHAR(190) NOT NULL,
            public_url VARCHAR(255) NOT NULL,
            ssh_host VARCHAR(190) NOT NULL DEFAULT '',
            ssh_port INT UNSIGNED NOT NULL DEFAULT 22,
            ssh_user VARCHAR(120) NOT NULL DEFAULT '',
            remote_path VARCHAR(255) NOT NULL DEFAULT '',
            linked_admin_id INT NULL DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            last_checked_at DATETIME NULL DEFAULT NULL,
            last_http_status INT NULL DEFAULT NULL,
            last_http_ok TINYINT(1) NOT NULL DEFAULT 0,
            last_git_head VARCHAR(40) NULL DEFAULT NULL,
            last_error VARCHAR(255) NULL DEFAULT NULL,
            notes VARCHAR(255) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_company_mis_slug (slug),
            KEY idx_company_mis_status (status),
            KEY idx_company_mis_linked (linked_admin_id)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/** @return array<string,array{password?:string}> */
function pcvc_company_mis_load_secrets(): array
{
    $path = pcvc_company_mis_secrets_path();
    if (!is_file($path)) {
        return [];
    }
    $json = json_decode((string) file_get_contents($path), true);
    return is_array($json) ? $json : [];
}

/** @param array<string,array{password?:string}> $secrets */
function pcvc_company_mis_save_secrets(array $secrets): void
{
    $path = pcvc_company_mis_secrets_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    file_put_contents($path, json_encode($secrets, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($path, 0600);
}

function pcvc_company_mis_set_password(string $slug, string $password): void
{
    $slug = strtolower(trim($slug));
    if ($slug === '') {
        return;
    }
    $secrets = pcvc_company_mis_load_secrets();
    $secrets[$slug] = ['password' => $password];
    pcvc_company_mis_save_secrets($secrets);
}

function pcvc_company_mis_get_password(string $slug): string
{
    $secrets = pcvc_company_mis_load_secrets();
    $slug = strtolower(trim($slug));
    $pass = $secrets[$slug]['password'] ?? '';
    return is_string($pass) ? $pass : '';
}

function pcvc_company_mis_get_import_token(string $slug): string
{
    $secrets = pcvc_company_mis_load_secrets();
    $slug = strtolower(trim($slug));
    $token = $secrets[$slug]['import_token'] ?? '';
    return is_string($token) ? trim($token) : '';
}

/**
 * @return list<array<string,mixed>>
 */
function pcvc_company_mis_list(mysqli $conn): array
{
    pcvc_company_mis_ensure_schema($conn);
    $rows = [];
    $res = $conn->query('SELECT * FROM company_mis_instances ORDER BY company_name ASC, id ASC');
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function pcvc_company_mis_by_slug(mysqli $conn, string $slug): ?array
{
    pcvc_company_mis_ensure_schema($conn);
    $slug = strtolower(trim($slug));
    $st = $conn->prepare('SELECT * FROM company_mis_instances WHERE slug = ? LIMIT 1');
    if (!$st) {
        return null;
    }
    $st->bind_param('s', $slug);
    $st->execute();
    $row = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    return $row;
}

function pcvc_company_mis_by_id(mysqli $conn, int $id): ?array
{
    pcvc_company_mis_ensure_schema($conn);
    $st = $conn->prepare('SELECT * FROM company_mis_instances WHERE id = ? LIMIT 1');
    if (!$st) {
        return null;
    }
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    return $row;
}

/**
 * Probe public URL and optionally SSH git HEAD.
 *
 * @return array{ok:bool,http_ok:bool,http_status:int,git_head:string,error:string}
 */
function pcvc_company_mis_probe(array $instance): array
{
    $result = [
        'ok' => false,
        'http_ok' => false,
        'http_status' => 0,
        'git_head' => '',
        'error' => '',
    ];
    $url = trim((string) ($instance['public_url'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        $result['error'] = 'Invalid public URL.';
        return $result;
    }

    $ch = curl_init(rtrim($url, '/') . '/');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_NOBODY => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'ParrotMIS-CompanyMonitor/1.0',
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    if ($status === 0) {
        // Some hosts reject HEAD; retry GET.
        $ch = curl_init(rtrim($url, '/') . '/');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'ParrotMIS-CompanyMonitor/1.0',
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
    }
    $result['http_status'] = $status;
    $result['http_ok'] = $status >= 200 && $status < 400;
    if (!$result['http_ok'] && $cerr !== '') {
        $result['error'] = $cerr;
    }

    $host = trim((string) ($instance['ssh_host'] ?? ''));
    $user = trim((string) ($instance['ssh_user'] ?? ''));
    $port = (int) ($instance['ssh_port'] ?? 22);
    $path = trim((string) ($instance['remote_path'] ?? ''));
    $slug = (string) ($instance['slug'] ?? '');
    $password = pcvc_company_mis_get_password($slug);
    if ($host !== '' && $user !== '' && $password !== '' && $path !== '') {
        $git = pcvc_company_mis_ssh_git_head($host, $port, $user, $password, $path);
        if ($git['ok']) {
            $result['git_head'] = $git['head'];
        } elseif ($result['error'] === '') {
            $result['error'] = $git['error'];
        }
    }

    $result['ok'] = $result['http_ok'];
    return $result;
}

/**
 * @return array{ok:bool,head:string,error:string}
 */
function pcvc_company_mis_ssh_git_head(string $host, int $port, string $user, string $password, string $remotePath): array
{
    $out = ['ok' => false, 'head' => '', 'error' => ''];
    if (!function_exists('ssh2_connect')) {
        // Fallback: paramiko via python when available (Windows HQ box).
        return pcvc_company_mis_ssh_git_head_python($host, $port, $user, $password, $remotePath);
    }
    $conn = @ssh2_connect($host, $port > 0 ? $port : 22);
    if ($conn === false) {
        $out['error'] = 'SSH connect failed.';
        return $out;
    }
    if (!@ssh2_auth_password($conn, $user, $password)) {
        $out['error'] = 'SSH authentication failed.';
        return $out;
    }
    $cmd = 'cd ' . escapeshellarg($remotePath) . ' && git rev-parse --short HEAD 2>/dev/null';
    $stream = @ssh2_exec($conn, $cmd);
    if ($stream === false) {
        $out['error'] = 'SSH exec failed.';
        return $out;
    }
    stream_set_blocking($stream, true);
    $raw = trim((string) stream_get_contents($stream));
    fclose($stream);
    if ($raw === '' || !preg_match('/^[0-9a-f]{7,40}$/i', $raw)) {
        $out['error'] = 'Could not read remote git HEAD.';
        return $out;
    }
    $out['ok'] = true;
    $out['head'] = strtolower($raw);
    return $out;
}

/**
 * @return array{ok:bool,head:string,error:string}
 */
function pcvc_company_mis_ssh_git_head_python(string $host, int $port, string $user, string $password, string $remotePath): array
{
    $out = ['ok' => false, 'head' => '', 'error' => ''];
    $tmp = tempnam(sys_get_temp_dir(), 'cmis');
    if ($tmp === false) {
        $out['error'] = 'Temp file failed.';
        return $out;
    }
    $py = $tmp . '.py';
    @unlink($tmp);
    $script = <<<'PY'
import json, sys
try:
    import paramiko
except Exception as e:
    print(json.dumps({"ok": False, "error": "paramiko missing: " + str(e)}))
    sys.exit(0)
host, port, user, password, path = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4], sys.argv[5]
client = paramiko.SSHClient()
client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
try:
    client.connect(host, port=port, username=user, password=password, timeout=25)
    _, stdout, stderr = client.exec_command(f"cd {path!r} && git rev-parse --short HEAD", timeout=60)
    head = stdout.read().decode("utf-8", "replace").strip()
    err = stderr.read().decode("utf-8", "replace").strip()
    client.close()
    if head:
        print(json.dumps({"ok": True, "head": head}))
    else:
        print(json.dumps({"ok": False, "error": err or "empty HEAD"}))
except Exception as e:
    print(json.dumps({"ok": False, "error": str(e)}))
PY;
    file_put_contents($py, $script);
    $cmd = 'py -3 ' . escapeshellarg($py) . ' '
        . escapeshellarg($host) . ' '
        . escapeshellarg((string) ($port > 0 ? $port : 22)) . ' '
        . escapeshellarg($user) . ' '
        . escapeshellarg($password) . ' '
        . escapeshellarg($remotePath);
    $raw = [];
    $code = 0;
    @exec($cmd, $raw, $code);
    @unlink($py);
    $line = trim(implode("\n", $raw));
    $decoded = json_decode($line, true);
    if (!is_array($decoded)) {
        $out['error'] = 'SSH probe failed.';
        return $out;
    }
    if (!empty($decoded['ok']) && !empty($decoded['head'])) {
        $out['ok'] = true;
        $out['head'] = strtolower(trim((string) $decoded['head']));
        return $out;
    }
    $out['error'] = trim((string) ($decoded['error'] ?? 'SSH probe failed.'));
    return $out;
}

function pcvc_company_mis_store_probe(mysqli $conn, int $id, array $probe): void
{
    $httpOk = !empty($probe['http_ok']) ? 1 : 0;
    $status = (int) ($probe['http_status'] ?? 0);
    $head = trim((string) ($probe['git_head'] ?? ''));
    $err = trim((string) ($probe['error'] ?? ''));
    if (strlen($err) > 250) {
        $err = substr($err, 0, 250);
    }
    $st = $conn->prepare(
        'UPDATE company_mis_instances
         SET last_checked_at = NOW(),
             last_http_status = ?,
             last_http_ok = ?,
             last_git_head = NULLIF(?, \'\'),
             last_error = NULLIF(?, \'\')
         WHERE id = ?'
    );
    if ($st) {
        $st->bind_param('iissi', $status, $httpOk, $head, $err, $id);
        $st->execute();
        $st->close();
    }
}

/**
 * Ensure HQ company account + CCN MIS instance exist.
 *
 * @return array{company_id:int,instance_id:int,created_company:bool,created_instance:bool}
 */
function pcvc_company_mis_seed_ccn(mysqli $conn): array
{
    pcvc_ensure_staff_account_columns($conn);
    pcvc_company_mis_ensure_schema($conn);

    $email = 'infos@ccnparrotcanada.com';
    $companyName = 'CCN Parrot Canada';
    $publicUrl = 'https://mis.ccnparrotcanada.com/';
    $slug = 'ccn-parrot-canada';
    $createdCompany = false;
    $createdInstance = false;
    $companyId = 0;

    $st = $conn->prepare(
        "SELECT id FROM admins
         WHERE LOWER(TRIM(email)) = ?
            OR LOWER(TRIM(COALESCE(company_website_url,''))) LIKE '%mis.ccnparrotcanada.com%'
            OR LOWER(TRIM(COALESCE(company_name,''))) = ?
         LIMIT 1"
    );
    if ($st) {
        $st->bind_param('ss', $email, $companyName);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        $companyId = (int) ($row['id'] ?? 0);
    }

    if ($companyId < 1) {
        $password = bin2hex(random_bytes(8));
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $username = $email;
        $first = 'CCN';
        $last = 'Parrot Canada';
        $full = 'CCN Parrot Canada';
        $phone = '+250000000000';
        $reg = 'CCN-MIS';
        $address = 'CCN Parrot Canada — hosted MIS';
        $cphone = '+250000000000';
        $website = $publicUrl;
        $accountType = 'company';
        $status = 'active';
        $role = 'agent';
        $ins = $conn->prepare(
            'INSERT INTO admins (
                username, email, password_hash, role, account_type, account_status,
                first_name, last_name, full_name, phone_number,
                company_name, company_registration, company_address, company_phone, company_website_url
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        if ($ins) {
            $ins->bind_param(
                'sssssssssssssss',
                $username,
                $email,
                $hash,
                $role,
                $accountType,
                $status,
                $first,
                $last,
                $full,
                $phone,
                $companyName,
                $reg,
                $address,
                $cphone,
                $website
            );
            if ($ins->execute()) {
                $companyId = (int) $conn->insert_id;
                $createdCompany = true;
            }
            $ins->close();
        }
    } else {
        $website = $publicUrl;
        $name = $companyName;
        $upd = $conn->prepare(
            "UPDATE admins
             SET account_type = 'company',
                 account_status = IF(LOWER(TRIM(COALESCE(account_status,'')))='inactive','inactive','active'),
                 company_name = IF(TRIM(COALESCE(company_name,''))='', ?, company_name),
                 company_website_url = ?
             WHERE id = ? LIMIT 1"
        );
        if ($upd) {
            $upd->bind_param('ssi', $name, $website, $companyId);
            $upd->execute();
            $upd->close();
        }
    }

    $existing = pcvc_company_mis_by_slug($conn, $slug);
    if ($existing === null) {
        $host = '162.254.39.44';
        $port = 21098;
        $user = 'visawgnz';
        $remotePath = '/home/visawgnz/mis.ccnparrotcanada.com';
        $status = 'active';
        $notes = 'Hosted company MIS on cPanel (visawgnz)';
        if ($companyId > 0) {
            $ins = $conn->prepare(
                'INSERT INTO company_mis_instances
                    (slug, company_name, public_url, ssh_host, ssh_port, ssh_user, remote_path, linked_admin_id, status, notes)
                 VALUES (?,?,?,?,?,?,?,?,?,?)'
            );
            if ($ins) {
                $ins->bind_param(
                    'ssssississ',
                    $slug,
                    $companyName,
                    $publicUrl,
                    $host,
                    $port,
                    $user,
                    $remotePath,
                    $companyId,
                    $status,
                    $notes
                );
                $createdInstance = $ins->execute();
                $ins->close();
            }
        } else {
            $ins = $conn->prepare(
                'INSERT INTO company_mis_instances
                    (slug, company_name, public_url, ssh_host, ssh_port, ssh_user, remote_path, status, notes)
                 VALUES (?,?,?,?,?,?,?,?,?)'
            );
            if ($ins) {
                $ins->bind_param(
                    'ssssissss',
                    $slug,
                    $companyName,
                    $publicUrl,
                    $host,
                    $port,
                    $user,
                    $remotePath,
                    $status,
                    $notes
                );
                $createdInstance = $ins->execute();
                $ins->close();
            }
        }
        $existing = pcvc_company_mis_by_slug($conn, $slug);
    } elseif ($companyId > 0 && (int) ($existing['linked_admin_id'] ?? 0) < 1) {
        $instanceId = (int) $existing['id'];
        $upd = $conn->prepare('UPDATE company_mis_instances SET linked_admin_id = ? WHERE id = ?');
        if ($upd) {
            $upd->bind_param('ii', $companyId, $instanceId);
            $upd->execute();
            $upd->close();
        }
        $existing = pcvc_company_mis_by_slug($conn, $slug);
    }

    return [
        'company_id' => $companyId,
        'instance_id' => (int) ($existing['id'] ?? 0),
        'created_company' => $createdCompany,
        'created_instance' => $createdInstance,
    ];
}
