<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/qatar_work_contract.php';
require_once __DIR__ . '/helpers/mail_smtp.php';

header('Content-Type: application/json');

qatar_work_contract_ensure_schema($conn);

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
$stmt = $conn->prepare("SELECT id, pdf_path, client_name, email, reference_number, language FROM qatar_work_contracts WHERE id = ? AND status = 'signed' LIMIT 1");
$stmt->bind_param('i', $contractId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    echo json_encode(['success' => false, 'error' => 'Contract not found']);
    exit;
}

$path = (string) ($row['pdf_path'] ?? '');
$absolute = $path !== '' ? __DIR__ . '/' . ltrim($path, '/\\') : '';
if ($absolute === '' || !is_file($absolute)) {
    $path = qatar_work_contract_pdf($conn, $contractId);
    $absolute = $path !== '' ? __DIR__ . '/' . ltrim($path, '/\\') : '';
}
if ($absolute === '' || !is_file($absolute)) {
    echo json_encode(['success' => false, 'error' => 'PDF file not found']);
    exit;
}

$clientEmail = trim((string) ($row['email'] ?? ''));
$clientName = trim((string) ($row['client_name'] ?? 'Client'));
if (!filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'error' => 'Invalid client email']);
    exit;
}

$safeName = htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8');
$isFrench = qatar_work_contract_lang($row) === 'french';
if ($isFrench) {
    $subject = 'Votre contrat de travail Qatar signé - Parrot Canada Visa Consultant';
    $pdfName = 'Contrat_Travail_Qatar_' . $contractId . '.pdf';
    $body = "
<div style='font-family:Arial,sans-serif;font-size:14px;color:#222;line-height:1.6'>
    <p><strong>Parrot Canada Visa Consultant</strong></p>
    <p>Bonjour {$safeName},</p>
    <p>Veuillez trouver ci-joint votre <strong>Accord de service – Travail au Qatar</strong> signé.</p>
    <p>Conservez cette copie pour vos dossiers. Pour toute question, répondez à ce courriel.</p>
    <p style='margin-top:30px'>Cordialement,<br><strong>Parrot Canada Visa Consultant</strong></p>
</div>";
} else {
    $subject = 'Your Signed Qatar Work Contract - Parrot Canada Visa Consultant';
    $pdfName = 'Qatar_Work_Contract_' . $contractId . '.pdf';
    $body = "
<div style='font-family:Arial,sans-serif;font-size:14px;color:#222;line-height:1.6'>
    <p><strong>Parrot Canada Visa Consultant</strong></p>
    <p>Dear {$safeName},</p>
    <p>Please find attached your signed <strong>Work in Qatar – Service Agreement</strong>.</p>
    <p>Keep this copy for your records. If you have any questions, reply to this email.</p>
    <p style='margin-top:30px'>Kind regards,<br><strong>Parrot Canada Visa Consultant</strong></p>
</div>";
}

$sent = sendSMTPMail(
    $clientEmail,
    $subject,
    $body,
    [['path' => $absolute, 'name' => $pdfName]]
);

if (!$sent) {
    echo json_encode(['success' => false, 'error' => 'Email failed to send. Check SMTP settings.']);
    exit;
}

$update = $conn->prepare('UPDATE qatar_work_contracts SET sent_at = NOW() WHERE id = ?');
$update->bind_param('i', $contractId);
$update->execute();
$update->close();

echo json_encode(['success' => true]);
exit;
