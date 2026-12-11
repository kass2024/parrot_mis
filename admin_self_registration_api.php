<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/self_registration.php';
require_once __DIR__ . '/helpers/company_view_as.php';

header('Content-Type: application/json; charset=utf-8');

function sr_admin_json(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($conn) || $conn->connect_error) {
    sr_admin_json(['ok' => false, 'error' => 'Database unavailable.'], 500);
}

$adminId = (int) ($_SESSION['admin_id'] ?? $_SESSION['id'] ?? 0);
if ($adminId <= 0) {
    sr_admin_json(['ok' => false, 'error' => 'Unauthorized.'], 403);
}

$dataAdminId = pcvc_effective_data_admin_id($conn);
$isSuper = pcvc_self_reg_has_hq_access($conn);
$action = trim((string) ($_POST['action'] ?? $_GET['action'] ?? ''));
pcvc_self_reg_ensure_schema($conn);

if ($action === 'issue_link' || $action === 'issue_manual') {
    try {
        $source = $action === 'issue_manual' ? 'manual' : 'link';
        $issuerId = $dataAdminId > 0 ? $dataAdminId : $adminId;
        $refName = pcvc_self_reg_admin_label($conn, $issuerId);
        $created = pcvc_self_reg_issue_link($conn, $issuerId, $source, $issuerId, $refName);
        $url = $action === 'issue_manual'
            ? pcvc_self_reg_public_url($created['token'])
            : pcvc_self_reg_referral_url($issuerId);
        sr_admin_json([
            'ok' => true,
            'id' => $created['id'],
            'token' => $created['token'],
            'source' => $source,
            'url' => $url,
            'referral_url' => pcvc_self_reg_referral_url($issuerId),
        ]);
    } catch (Throwable $e) {
        sr_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

if ($action === 'transfer') {
    if (!$isSuper) {
        sr_admin_json(['ok' => false, 'error' => 'Only superadmin or Admission Manager can transfer applications.'], 403);
    }
    $id = (int) ($_POST['id'] ?? 0);
    $assignee = (int) ($_POST['assigned_to_admin_id'] ?? 0);
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $reg = pcvc_self_reg_find_by_id($conn, $id);
    if (!$reg) {
        sr_admin_json(['ok' => false, 'error' => 'Application not found.'], 404);
    }
    try {
        pcvc_self_reg_transfer($conn, $id, $assignee, $adminId, $notes);
        sr_admin_json(['ok' => true, 'message' => 'Transferred for follow-up.']);
    } catch (Throwable $e) {
        sr_admin_json(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

if ($action === 'delete') {
    if (!$isSuper) {
        sr_admin_json(['ok' => false, 'error' => 'Only superadmin or Admission Manager can delete applications.'], 403);
    }
    $id = (int) ($_POST['id'] ?? 0);
    try {
        pcvc_self_reg_delete($conn, $id);
        sr_admin_json(['ok' => true, 'message' => 'Application deleted.']);
    } catch (Throwable $e) {
        sr_admin_json(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

if ($action === 'set_status') {
    $id = (int) ($_POST['id'] ?? 0);
    $status = trim((string) ($_POST['followup_status'] ?? ''));
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $reg = pcvc_self_reg_find_by_id($conn, $id);
    if (!$reg) {
        sr_admin_json(['ok' => false, 'error' => 'Application not found.'], 404);
    }

    if (!pcvc_self_reg_can_access_row($reg, $adminId, $isSuper)) {
        sr_admin_json(['ok' => false, 'error' => 'You can only update applications assigned to you or from your referral link.'], 403);
    }

    try {
        pcvc_self_reg_update_followup($conn, $id, $status, $notes);
        sr_admin_json(['ok' => true, 'message' => 'Status updated.']);
    } catch (Throwable $e) {
        sr_admin_json(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

if ($action === 'add_additional') {
    $id = (int) ($_POST['id'] ?? 0);
    $reg = pcvc_self_reg_find_by_id($conn, $id);
    if (!$reg) {
        sr_admin_json(['ok' => false, 'error' => 'Application not found.'], 404);
    }
    if (!pcvc_self_reg_can_access_row($reg, $dataAdminId > 0 ? $dataAdminId : $adminId, $isSuper)) {
        sr_admin_json(['ok' => false, 'error' => 'Not authorized for this application.'], 403);
    }
    try {
        $created = pcvc_self_reg_issue_additional_for_existing($conn, $id, $dataAdminId > 0 ? $dataAdminId : $adminId);
        sr_admin_json([
            'ok' => true,
            'id' => $created['id'],
            'token' => $created['token'],
            'url' => $created['url'],
        ]);
    } catch (Throwable $e) {
        sr_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

if ($action === 'notify_missing_docs') {
    require_once __DIR__ . '/helpers/application_documents_admin.php';
    $id = (int) ($_POST['id'] ?? 0);
    $reg = pcvc_self_reg_find_by_id($conn, $id);
    if (!$reg) {
        sr_admin_json(['ok' => false, 'error' => 'Application not found.'], 404);
    }
    if (!pcvc_self_reg_can_access_row($reg, $dataAdminId > 0 ? $dataAdminId : $adminId, $isSuper)) {
        sr_admin_json(['ok' => false, 'error' => 'Not authorized for this application.'], 403);
    }
    $sendWa = !isset($_POST['send_whatsapp']) || $_POST['send_whatsapp'] === '1' || $_POST['send_whatsapp'] === 'true';
    $sendEm = !isset($_POST['send_email']) || $_POST['send_email'] === '1' || $_POST['send_email'] === 'true';
    if (!$sendWa && !$sendEm) {
        sr_admin_json(['ok' => false, 'error' => 'Select WhatsApp and/or Email.'], 422);
    }
    $slots = pcvc_self_reg_document_slots();
    $docs = pcvc_self_reg_documents_map($conn, $id);
    $postedKeys = $_POST['doc_keys'] ?? null;
    $missingLabels = [];
    if (is_array($postedKeys) && $postedKeys !== []) {
        foreach ($postedKeys as $dk) {
            $dk = (string) $dk;
            if (isset($slots[$dk])) {
                $missingLabels[] = (string) ($slots[$dk]['label'] ?? $dk);
            }
        }
    } else {
        foreach ($slots as $sk => $si) {
            if (!isset($docs[$sk])) {
                $missingLabels[] = (string) ($si['label'] ?? $sk);
            }
        }
    }
    if ($missingLabels === []) {
        sr_admin_json(['ok' => false, 'error' => 'Select at least one missing document.'], 422);
    }
    $name = trim((string) ($reg['full_name'] ?? '')) ?: 'Student';
    $phone = trim((string) ($_POST['phone'] ?? $reg['whatsapp'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? $reg['email'] ?? ''));
    $portalUrl = pcvc_app_student_portal_url();
    $docList = implode(', ', $missingLabels);
    $customMessage = trim((string) ($_POST['custom_message'] ?? ''));

    $waOut = ['sent' => false, 'method' => '', 'error' => '', 'not_on_whatsapp' => false, 'to' => $phone];
    if ($sendWa) {
        $sessionBody = $customMessage !== ''
            ? $customMessage
            : pcvc_app_missing_docs_whatsapp_session_body($name, $docList, $portalUrl, '');
        $waOut = pcvc_app_send_missing_docs_whatsapp($phone, $name, $docList, $portalUrl, $sessionBody);
    }
    $emOut = ['sent' => false, 'error' => '', 'to' => $email];
    if ($sendEm) {
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $emOut['error'] = 'Valid student email is required.';
        } else {
            $emSent = pcvc_app_send_missing_docs_email($email, $name, $missingLabels, $portalUrl, '', $customMessage);
            $emOut['sent'] = $emSent;
            if (!$emSent) {
                $emOut['error'] = 'Email delivery failed.';
            }
        }
    }
    sr_admin_json([
        'ok' => true,
        'whatsapp' => $waOut,
        'email' => $emOut,
        'missing_count' => count($missingLabels),
    ]);
}

if ($action === 'kpis') {
    sr_admin_json([
        'ok' => true,
        'kpis' => $isSuper ? pcvc_self_reg_kpis($conn) : pcvc_self_reg_kpis($conn, $adminId),
    ]);
}

sr_admin_json(['ok' => false, 'error' => 'Unknown action.'], 400);
