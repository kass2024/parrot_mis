<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/dongseo_forms.php';

$dongseoProgram = 'language';
dongseo_ensure_schema($conn, $dongseoProgram);

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}
$viewer = pcvc_application_report_viewer($conn);
if ($viewer['account_type'] !== 'personal'
    || !(pcvc_is_superadmin_role($viewer['role']) || pcvc_is_admission_manager_role($viewer['role']))) {
    http_response_code(403);
    exit('This page is for admissions reviewers.');
}

$tokenKey = 'dongseo_language_review_token';
$_SESSION[$tokenKey] ??= bin2hex(random_bytes(32));
$token = (string) $_SESSION[$tokenKey];
$status = $_GET['status'] ?? 'all';
$statuses = ['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];
if (!is_string($status) || !isset($statuses[$status])) {
    $status = 'all';
}
$defaultRecipients = dongseo_load_recipient_prefs($dongseoProgram);
$table = dongseo_program($dongseoProgram)['table'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['token'] ?? null;
    if (!is_string($postedToken) || !hash_equals($token, $postedToken)) {
        http_response_code(403);
        exit('Reload the page and try again.');
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save_recipients') {
        $picked = dongseo_normalize_recipients($dongseoProgram, $_POST['recipients'] ?? []);
        dongseo_save_recipient_prefs($dongseoProgram, $picked);
        $_SESSION['dongseo_language_notice'] = 'Approval email recipients saved. CC stays ' . dongseo_approval_cc_email() . '.';
        header('Location: korea-language-applications.php?status=' . rawurlencode($status), true, 303);
        exit;
    }
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id || !in_array($action, ['approve', 'reject', 'retry'], true)) {
        http_response_code(400);
        exit('Invalid review action.');
    }
    $recipients = dongseo_normalize_recipients($dongseoProgram, $_POST['recipients'] ?? $defaultRecipients);
    if (in_array($action, ['approve', 'retry'], true)) {
        dongseo_save_recipient_prefs($dongseoProgram, $recipients);
    }
    session_write_close();
    $notice = dongseo_review_application(
        $conn,
        $dongseoProgram,
        $id,
        (int) $viewer['id'],
        $action,
        static function (array $application) use ($dongseoProgram, $recipients): bool {
            return dongseo_send_approved_application($dongseoProgram, $application, $recipients);
        }
    );
    session_start();
    $_SESSION['dongseo_language_notice'] = $notice;
    header('Location: korea-language-applications.php?status=' . rawurlencode($status), true, 303);
    exit;
}

if (isset($_GET['pdf'])) {
    $id = filter_var($_GET['pdf'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $application = $id ? dongseo_application_by_id($conn, $dongseoProgram, $id) : null;
    if ($application === null) {
        http_response_code(404);
        exit('Application not found.');
    }
    session_write_close();
    $pdf = dongseo_application_pdf($dongseoProgram, json_decode((string) $application['form_data'], true, 512, JSON_THROW_ON_ERROR));
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="KLP-' . $application['reference_id'] . '.pdf"');
    echo $pdf;
    exit;
}

$notice = (string) ($_SESSION['dongseo_language_notice'] ?? '');
unset($_SESSION['dongseo_language_notice']);
$number = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$offset = ($number - 1) * 50;
$stmt = $conn->prepare(
    "SELECT id, reference_id, given_name, surname, email, status, emailed_at, email_attempted_at, created_at
     FROM `{$table}` WHERE (? = 'all' OR status = ?) ORDER BY created_at DESC, id DESC LIMIT 51 OFFSET {$offset}"
);
$stmt->bind_param('ss', $status, $status);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$hasNext = count($rows) > 50;
if ($hasNext) {
    array_pop($rows);
}
$defaultRecipients = dongseo_load_recipient_prefs($dongseoProgram);
require __DIR__ . '/includes/dongseo_applications_admin.php';
