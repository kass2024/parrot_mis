<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/work_contracts_schema.php';
require_once __DIR__ . '/helpers/mail_smtp.php';

header('Content-Type: application/json');

pcvc_ensure_work_contracts_schema($conn);

if (!isset($_SESSION['admin_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', (string) $_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

if (!isset($_POST['contract_id']) || !ctype_digit((string) $_POST['contract_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid contract ID']);
    exit;
}

$contractId = (int) $_POST['contract_id'];

$stmt = $conn->prepare("
    SELECT
        id,
        pdf_path,
        signature_image,
        company_name,
        company_email,
        representative_name,
        representative_email
    FROM work_contracts
    WHERE id = ? AND status = 'signed'
    LIMIT 1
");
$stmt->bind_param('i', $contractId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    echo json_encode(['success' => false, 'error' => 'Contract not found']);
    exit;
}

$pdfPath = (string) ($row['pdf_path'] ?? '');
if (!empty($row['signature_image'])) {
    require_once __DIR__ . '/generate-work-contract-pdf-professional.php';
    $generated = generateWorkContractPDF($contractId);
    if ($generated) {
        $pdfPath = $generated;
        $updPath = $conn->prepare('UPDATE work_contracts SET pdf_path = ? WHERE id = ?');
        $updPath->bind_param('si', $pdfPath, $contractId);
        $updPath->execute();
        $updPath->close();
    }
}

if ($pdfPath === '' || !is_file($pdfPath)) {
    echo json_encode(['success' => false, 'error' => 'PDF file not found']);
    exit;
}

$clientEmail = trim((string) ($row['company_email'] ?: $row['representative_email'] ?: ''));
$clientName = trim((string) ($row['representative_name'] ?: $row['company_name'] ?: 'Partner'));

if (!filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'error' => 'Invalid partner email']);
    exit;
}

$safeName = htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8');
$safeCompany = htmlspecialchars((string) ($row['company_name'] ?? ''), ENT_QUOTES, 'UTF-8');
$body = "
<div style='font-family:Arial,sans-serif;font-size:14px;color:#222;line-height:1.6'>
    <p><strong>Parrot Canada Visa Consultant</strong></p>
    <p>Dear {$safeName},</p>
    <p>Please find attached your signed <strong>B2B Work Partnership Agreement</strong>"
    . ($safeCompany !== '' ? " for <strong>{$safeCompany}</strong>" : '')
    . ".</p>
    <p>Keep this copy for your records. If you have any questions, reply to this email.</p>
    <p style='margin-top:30px'>Kind regards,<br><strong>Parrot Canada Visa Consultant</strong></p>
</div>";

$sent = sendSMTPMail(
    $clientEmail,
    'Your Signed B2B Work Contract - Parrot Canada Visa Consultant',
    $body,
    [['path' => $pdfPath, 'name' => 'B2B_Work_Contract_' . $contractId . '.pdf']]
);

if (!$sent) {
    echo json_encode(['success' => false, 'error' => 'Email failed to send. Check SMTP settings.']);
    exit;
}

$update = $conn->prepare('UPDATE work_contracts SET sent_at = NOW() WHERE id = ?');
$update->bind_param('i', $contractId);
$update->execute();
$update->close();

echo json_encode(['success' => true]);
exit;
