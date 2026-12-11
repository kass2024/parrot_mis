<?php
declare(strict_types=1);

ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/netherlands_work_contract.php';

header('Content-Type: application/json');

function netherlands_fail(string $message, int $code = 400): void
{
    ob_clean();
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

$data = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($data)) {
    netherlands_fail('Invalid request.');
}

$token = trim((string) ($data['token'] ?? ''));
netherlands_work_contract_ensure_schema($conn);
$stmt = $conn->prepare('SELECT * FROM netherlands_work_contracts WHERE contract_token = ? LIMIT 1');
$stmt->bind_param('s', $token);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!is_array($row)) {
    netherlands_fail('This contract link is not valid.', 404);
}
if (($row['status'] ?? '') === 'signed') {
    ob_clean();
    echo json_encode(['success' => true, 'status' => 'already_signed']);
    exit;
}

$fields = [
    'client_name' => trim((string) ($data['client_name'] ?? '')),
    'passport_number' => trim((string) ($data['passport_number'] ?? '')),
    'nationality' => trim((string) ($data['nationality'] ?? '')),
    'phone' => trim((string) ($data['phone'] ?? '')),
    'email' => trim((string) ($data['email'] ?? '')),
    'partner_company' => trim((string) ($data['partner_company'] ?? '')),
    'agreement_date' => trim((string) ($data['agreement_date'] ?? '')),
];
foreach (['client_name', 'passport_number', 'nationality', 'phone', 'email', 'agreement_date'] as $required) {
    if ($fields[$required] === '') {
        netherlands_fail('Fill the required blanks before you sign.');
    }
}
if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
    netherlands_fail('Enter a valid email address.');
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fields['agreement_date']) !== 1) {
    netherlands_fail('Enter the date of the agreement.');
}
$signature = (string) ($data['signature'] ?? '');
if (!str_starts_with($signature, 'data:image/png;base64,')) {
    netherlands_fail('Draw your signature before you sign.');
}

$id = (int) $row['id'];
$sql = "UPDATE netherlands_work_contracts SET
    client_name = ?, passport_number = ?, nationality = ?, phone = ?, email = ?,
    partner_company = ?, agreement_date = ?, signature_image = ?,
    status = 'signed', signed_at = NOW()
    WHERE id = ? AND contract_token = ? AND status <> 'signed'";
$save = $conn->prepare($sql);
if (!$save) {
    netherlands_fail('Could not save this agreement.', 500);
}
$save->bind_param(
    'ssssssssis',
    $fields['client_name'],
    $fields['passport_number'],
    $fields['nationality'],
    $fields['phone'],
    $fields['email'],
    $fields['partner_company'],
    $fields['agreement_date'],
    $signature,
    $id,
    $token
);
$ok = $save->execute();
$save->close();
if (!$ok) {
    netherlands_fail('Could not save this agreement.', 500);
}

netherlands_work_contract_pdf($conn, $id);
ob_clean();
echo json_encode(['success' => true, 'status' => 'signed', 'contract_id' => $id]);
