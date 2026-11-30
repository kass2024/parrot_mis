<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/company_mis_instances.php';
require_once __DIR__ . '/helpers/hq_monitor_sso.php';
if (is_file(__DIR__ . '/helpers/env_bootstrap.php')) {
    require_once __DIR__ . '/helpers/env_bootstrap.php';
}

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
if ($adminId < 1 || !pcvc_current_user_is_superadmin($conn)) {
    http_response_code(403);
    exit('Only a superadmin can open a hosted company MIS dashboard.');
}

$slug = strtolower(trim((string) ($_GET['slug'] ?? $_POST['slug'] ?? '')));
$companyId = (int) ($_GET['company_id'] ?? $_POST['company_id'] ?? 0);
pcvc_company_mis_ensure_schema($conn);

$instance = null;
if ($slug !== '') {
    $instance = pcvc_company_mis_by_slug($conn, $slug);
} elseif ($companyId > 0) {
    $st = $conn->prepare('SELECT * FROM company_mis_instances WHERE linked_admin_id = ? LIMIT 1');
    if ($st) {
        $st->bind_param('i', $companyId);
        $st->execute();
        $instance = $st->get_result()->fetch_assoc() ?: null;
        $st->close();
    }
}

if ($instance === null) {
    http_response_code(404);
    exit('Hosted company MIS was not found.');
}

$hq = null;
$st = $conn->prepare('SELECT id, email, username, first_name, last_name, full_name, role FROM admins WHERE id = ? LIMIT 1');
if ($st) {
    $st->bind_param('i', $adminId);
    $st->execute();
    $hq = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
}
if (!$hq) {
    http_response_code(403);
    exit('HQ admin account not found.');
}

try {
    pcvc_hq_monitor_ensure_secret();
    $url = pcvc_hq_monitor_build_enter_url($instance, $hq);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Could not create monitor link.');
}

header('Location: ' . $url, true, 302);
exit;
