<?php
declare(strict_types=1);

/**
 * Consumes an HQ monitor SSO token and starts a local admin session
 * so HQ can use this company MIS dashboard without a password prompt.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/hq_monitor_sso.php';
if (is_file(__DIR__ . '/helpers/env_bootstrap.php')) {
    require_once __DIR__ . '/helpers/env_bootstrap.php';
}

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
if ($token === '') {
    http_response_code(400);
    exit('Missing monitor token. Open the company dashboard again from HQ Companies Management.');
}

$verified = pcvc_hq_monitor_verify_token($token);
if (empty($verified['ok'])) {
    http_response_code(403);
    exit(htmlspecialchars((string) ($verified['error'] ?? 'Monitor token rejected.'), ENT_QUOTES, 'UTF-8'));
}

$claims = $verified['claims'] ?? [];
$aud = strtolower(trim((string) ($claims['aud'] ?? '')));
$localSlug = pcvc_mis_instance_slug();
if ($localSlug === '') {
    http_response_code(403);
    exit('This MIS is not configured as a hosted company instance (missing PCVC_MIS_INSTANCE_SLUG).');
}
if ($aud === '' || !hash_equals($localSlug, $aud)) {
    http_response_code(403);
    exit('Monitor token is for a different company MIS.');
}

$resolved = pcvc_hq_monitor_resolve_local_admin($conn);
if (empty($resolved['ok'])) {
    http_response_code(503);
    exit(htmlspecialchars((string) ($resolved['error'] ?? 'Local admin unavailable.'), ENT_QUOTES, 'UTF-8'));
}

$admin = $resolved['admin'];
pcvc_hq_monitor_start_session($admin, $claims);
if (function_exists('pcvc_normalize_role_string')) {
    $_SESSION['role'] = pcvc_normalize_role_string((string) ($_SESSION['role'] ?? 'superadmin'));
}
if (function_exists('pcvc_ensure_director_role')) {
    pcvc_ensure_director_role($conn);
}

header('Location: admin-dashboard.php?hq_monitor=1', true, 302);
exit;
