<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/work_contract_invoice.php';
require_once __DIR__ . '/helpers/receipt_render.php';

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}

wc_invoice_ensure_schema($conn);
$invoice = wc_invoice_load($conn, trim((string) ($_GET['no'] ?? '')));
if (!$invoice) {
    http_response_code(404);
    exit('Invoice not found');
}
if ($invoice['country_key'] === 'portugal') {
    require_once __DIR__ . '/helpers/portugal_work_contract.php';
    portugal_contract_staff($conn);
    header('Cache-Control: private, no-store');
}

header('Content-Type: text/html; charset=utf-8');
echo pcvc_render_receipt_html(wc_invoice_receipt_data($invoice), [
    'auto_print' => true,
    'include_print_button' => true,
]);
