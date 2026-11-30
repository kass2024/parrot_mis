<?php
declare(strict_types=1);

/**
 * HQ → hosted company MIS monitor SSO (HMAC token, no password prompt).
 */

function pcvc_hq_monitor_secret_path(): string
{
    return dirname(__DIR__) . '/logs/hq_monitor_secret.txt';
}

function pcvc_hq_monitor_shared_secret(): string
{
    $env = trim((string) (getenv('PCVC_HQ_MONITOR_SECRET') ?: ''));
    if ($env === '' && isset($_ENV['PCVC_HQ_MONITOR_SECRET'])) {
        $env = trim((string) $_ENV['PCVC_HQ_MONITOR_SECRET']);
    }
    if ($env !== '') {
        return $env;
    }
    // Optional .env loader already used elsewhere may have put values in getenv.
    $path = pcvc_hq_monitor_secret_path();
    if (is_file($path)) {
        $raw = trim((string) file_get_contents($path));
        if ($raw !== '') {
            return $raw;
        }
    }
    return '';
}

function pcvc_hq_monitor_ensure_secret(): string
{
    $secret = pcvc_hq_monitor_shared_secret();
    if ($secret !== '') {
        return $secret;
    }
    $secret = bin2hex(random_bytes(32));
    $path = pcvc_hq_monitor_secret_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    file_put_contents($path, $secret, LOCK_EX);
    @chmod($path, 0600);
    return $secret;
}

function pcvc_mis_instance_slug(): string
{
    $slug = trim((string) (getenv('PCVC_MIS_INSTANCE_SLUG') ?: ($_ENV['PCVC_MIS_INSTANCE_SLUG'] ?? '')));
    if ($slug !== '') {
        return strtolower($slug);
    }
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (str_contains($host, 'mis.ccnparrotcanada.com')) {
        return 'ccn-parrot-canada';
    }
    return '';
}

/**
 * @param array<string,mixed> $claims
 */
function pcvc_hq_monitor_sign_token(array $claims, ?string $secret = null): string
{
    $secret = $secret ?? pcvc_hq_monitor_ensure_secret();
    if ($secret === '') {
        throw new RuntimeException('HQ monitor secret is not configured.');
    }
    $payload = json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        throw new RuntimeException('Could not encode monitor token.');
    }
    $body = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $secret, true)), '+/', '-_'), '=');
    return $body . '.' . $sig;
}

/**
 * @return array{ok:bool,claims?:array<string,mixed>,error?:string}
 */
function pcvc_hq_monitor_verify_token(string $token, ?string $secret = null): array
{
    $secret = $secret ?? pcvc_hq_monitor_shared_secret();
    if ($secret === '') {
        return ['ok' => false, 'error' => 'Monitor secret is not configured on this MIS.'];
    }
    $parts = explode('.', trim($token), 2);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return ['ok' => false, 'error' => 'Invalid monitor token.'];
    }
    [$body, $sig] = $parts;
    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $sig)) {
        return ['ok' => false, 'error' => 'Monitor token signature failed.'];
    }
    $pad = strlen($body) % 4;
    if ($pad > 0) {
        $body .= str_repeat('=', 4 - $pad);
    }
    $json = base64_decode(strtr($body, '-_', '+/'), true);
    $claims = json_decode((string) $json, true);
    if (!is_array($claims)) {
        return ['ok' => false, 'error' => 'Monitor token payload is invalid.'];
    }
    $exp = (int) ($claims['exp'] ?? 0);
    if ($exp < time()) {
        return ['ok' => false, 'error' => 'Monitor token expired. Open dashboard again from HQ.'];
    }
    if (($claims['purpose'] ?? '') !== 'company_monitor') {
        return ['ok' => false, 'error' => 'Monitor token purpose rejected.'];
    }
    return ['ok' => true, 'claims' => $claims];
}

/**
 * Build one-time monitor URL for a hosted instance.
 *
 * @param array<string,mixed> $instance
 * @param array<string,mixed> $hqAdmin
 */
function pcvc_hq_monitor_build_enter_url(array $instance, array $hqAdmin): string
{
    $public = rtrim(trim((string) ($instance['public_url'] ?? '')), '/');
    $slug = strtolower(trim((string) ($instance['slug'] ?? '')));
    if ($public === '' || $slug === '') {
        throw new InvalidArgumentException('Hosted company MIS is missing URL or slug.');
    }
    $now = time();
    $claims = [
        'v' => 1,
        'purpose' => 'company_monitor',
        'aud' => $slug,
        'iat' => $now,
        'exp' => $now + 120,
        'hq_admin_id' => (int) ($hqAdmin['id'] ?? 0),
        'hq_admin_email' => (string) ($hqAdmin['email'] ?? ''),
        'hq_admin_name' => trim((string) (($hqAdmin['full_name'] ?? '') !== ''
            ? $hqAdmin['full_name']
            : trim((string) (($hqAdmin['first_name'] ?? '') . ' ' . ($hqAdmin['last_name'] ?? ''))))),
        'nonce' => bin2hex(random_bytes(8)),
    ];
    $token = pcvc_hq_monitor_sign_token($claims);
    return $public . '/hq-monitor-login.php?token=' . rawurlencode($token);
}

/**
 * @return array{ok:bool,error?:string,admin?:array<string,mixed>}
 */
function pcvc_hq_monitor_resolve_local_admin(mysqli $conn): array
{
    $res = $conn->query(
        "SELECT * FROM admins
         WHERE LOWER(TRIM(REPLACE(COALESCE(role,''), '\n', ''))) IN ('superadmin','super_admin','super admin')
         ORDER BY id ASC
         LIMIT 1"
    );
    $row = $res ? ($res->fetch_assoc() ?: null) : null;
    if (!$row) {
        $res = $conn->query('SELECT * FROM admins ORDER BY id ASC LIMIT 1');
        $row = $res ? ($res->fetch_assoc() ?: null) : null;
    }
    if (!$row) {
        return ['ok' => false, 'error' => 'No local admin account exists on this company MIS.'];
    }
    $status = strtolower(trim((string) ($row['account_status'] ?? 'active')));
    if ($status === 'inactive' || $status === 'pending') {
        return ['ok' => false, 'error' => 'Local monitor admin account is not active.'];
    }
    return ['ok' => true, 'admin' => $row];
}

/**
 * Start a local session as if the HQ operator logged into this company MIS.
 *
 * @param array<string,mixed> $admin
 * @param array<string,mixed> $claims
 */
function pcvc_hq_monitor_start_session(array $admin, array $claims): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    // Fresh monitor session (do not keep a previous local login).
    $_SESSION = [];
    session_regenerate_id(true);

    $role = trim(str_replace(["\r", "\n"], '', (string) ($admin['role'] ?? 'superadmin')));
    if ($role === '') {
        $role = 'superadmin';
    }
    $_SESSION['id'] = (int) ($admin['id'] ?? 0);
    $_SESSION['admin_id'] = (int) ($admin['id'] ?? 0);
    $_SESSION['username'] = (string) ($admin['username'] ?? '');
    $_SESSION['name'] = (string) ($admin['full_name'] ?? '');
    $_SESSION['full_name'] = (string) ($admin['full_name'] ?? '');
    $_SESSION['email'] = (string) ($admin['email'] ?? '');
    if (function_exists('pcvc_normalize_role_string')) {
        $_SESSION['role'] = pcvc_normalize_role_string($role);
    } else {
        $_SESSION['role'] = $role;
    }
    $_SESSION['pcvc_hq_monitor'] = 1;
    $_SESSION['pcvc_hq_monitor_email'] = (string) ($claims['hq_admin_email'] ?? '');
    $_SESSION['pcvc_hq_monitor_name'] = (string) ($claims['hq_admin_name'] ?? '');
    $_SESSION['pcvc_hq_monitor_at'] = time();
}

function pcvc_is_hq_monitor_session(): bool
{
    return !empty($_SESSION['pcvc_hq_monitor']);
}

/** Main Parrot HQ MIS URL (used for “Back to main HQ” from hosted company MIS). */
function pcvc_hq_main_base_url(): string
{
    $env = trim((string) (getenv('PCVC_HQ_BASE_URL') ?: ($_ENV['PCVC_HQ_BASE_URL'] ?? '')));
    if ($env !== '') {
        return rtrim($env, '/');
    }
    return 'https://mis.visaconsultantcanada.com';
}

function pcvc_hq_main_return_url(string $path = 'admin-dashboard.php'): string
{
    $path = ltrim($path, '/');
    return pcvc_hq_main_base_url() . '/' . $path;
}
