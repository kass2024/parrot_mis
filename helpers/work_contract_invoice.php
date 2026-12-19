<?php
declare(strict_types=1);

/**
 * Shared invoicing engine for work contracts.
 * Records installment payments, generates official PDF receipts, and emails them to clients.
 */

function wc_invoice_countries(): array
{
    return [
        'qatar' => [
            'key' => 'qatar',
            'label' => 'Qatar – Work Contract',
            'program_title' => 'Work in Qatar – Service Agreement',
            'email_title' => 'Qatar work abroad receipt',
            'prefix' => 'INV-QAT-',
            'currency' => 'USD',
            'total_words' => 'Three Thousand US Dollars',
            'table' => 'qatar_work_contracts',
            'variant' => null,
            'contracts_url' => 'admin-qatar-contracts.php',
            'ensure_helper' => __DIR__ . '/qatar_work_contract.php',
            'ensure_fn' => 'qatar_work_contract_ensure_schema',
            'items' => [
                [
                    'code' => 'qat_inst_1',
                    'name' => 'Initial payment',
                    'amount' => 1000.00,
                    'when' => 'Before starting the process. Fully refundable without deductions if the work visa is not approved.',
                ],
                [
                    'code' => 'qat_inst_2',
                    'name' => 'Second installment',
                    'amount' => 2000.00,
                    'when' => 'Payable only after official work visa approval.',
                ],
            ],
        ],
        'poland' => [
            'key' => 'poland',
            'label' => 'Poland – Work Contract',
            'program_title' => 'Poland Work Client Service Agreement',
            'email_title' => 'Poland work abroad receipt',
            'prefix' => 'INV-PL-',
            'currency' => 'EUR',
            'total_words' => 'Three Thousand Five Hundred Euros',
            'table' => 'poland_work_contracts',
            'variant' => null,
            'contracts_url' => 'admin-poland-contracts.php',
            'ensure_helper' => __DIR__ . '/poland_work_contract.php',
            'ensure_fn' => 'poland_work_contract_ensure_schema',
            'items' => [
                [
                    'code' => 'pl_inst_1',
                    'name' => 'First installment',
                    'amount' => 1000.00,
                    'when' => 'Paid before the agreed process and services begin.',
                ],
                [
                    'code' => 'pl_inst_2',
                    'name' => 'Second installment',
                    'amount' => 1500.00,
                    'when' => 'Paid once authentic work-permit documentation is issued and available for verification.',
                ],
                [
                    'code' => 'pl_inst_3',
                    'name' => 'Third installment',
                    'amount' => 1000.00,
                    'when' => 'Paid once the Polish visa is approved.',
                ],
            ],
        ],
        'sponsored_netherlands' => [
            'key' => 'sponsored_netherlands',
            'label' => 'Sponsored Netherlands – Work Contract',
            'program_title' => 'Sponsored Recruitment Service Agreement',
            'email_title' => 'Sponsored Netherlands work contract receipt',
            'prefix' => 'INV-NLS-',
            'currency' => 'EUR',
            'total_words' => 'Three Thousand Five Hundred Euros',
            'table' => 'netherlands_work_contracts',
            'variant' => 'sponsored',
            'contracts_url' => 'admin-sponsored-netherlands-contracts.php',
            'ensure_helper' => __DIR__ . '/netherlands_work_contract.php',
            'ensure_fn' => 'netherlands_work_contract_ensure_schema',
            'items' => [
                [
                    'code' => 'nls_inst_1',
                    'name' => 'First installment',
                    'amount' => 1000.00,
                    'when' => 'Parrot — Before starting the process. Refundable in full if the work permit is refused.',
                ],
                [
                    'code' => 'nls_inst_2',
                    'name' => 'Second installment',
                    'amount' => 1500.00,
                    'when' => 'Parrot — After official work permit approval.',
                ],
                [
                    'code' => 'nls_inst_3',
                    'name' => 'Third installment',
                    'amount' => 1000.00,
                    'when' => 'Parrot — Only after visa approval.',
                ],
            ],
        ],
        'netherlands' => [
            'key' => 'netherlands',
            'label' => 'Netherlands – Work Contract',
            'program_title' => 'Work in the Netherlands Recruitment Service Agreement',
            'email_title' => 'Netherlands work contract receipt',
            'prefix' => 'INV-NL-',
            'currency' => 'EUR',
            'total_words' => 'Three Thousand Five Hundred Euros',
            'table' => 'netherlands_work_contracts',
            'variant' => 'standard',
            'contracts_url' => 'admin-netherlands-contracts.php',
            'ensure_helper' => __DIR__ . '/netherlands_work_contract.php',
            'ensure_fn' => 'netherlands_work_contract_ensure_schema',
            'items' => [
                [
                    'code' => 'nl_inst_1',
                    'name' => 'First installment (Parrot)',
                    'amount' => 500.00,
                    'when' => 'Parrot — Before starting the process. Refundable in full if the work permit is refused.',
                ],
                [
                    'code' => 'nl_inst_2',
                    'name' => 'Second installment (Parrot)',
                    'amount' => 1000.00,
                    'when' => 'Parrot — Only after visa approval.',
                ],
                [
                    'code' => 'nl_inst_3',
                    'name' => 'Netherlands company fee',
                    'amount' => 2000.00,
                    'when' => 'Netherlands company — Over 12 months after arrival in the Netherlands.',
                ],
            ],
        ],
        'portugal' => [
            'key' => 'portugal',
            'label' => 'Portugal – Warehouse Recruitment',
            'program_title' => 'Portugal Warehouse Worker Recruitment Service Agreement',
            'email_title' => 'Portugal warehouse recruitment receipt',
            'prefix' => 'INV-PT-',
            'currency' => 'GBP',
            'total_words' => 'Two Thousand Four Hundred British Pounds',
            'table' => 'portugal_work_contracts',
            'variant' => null,
            'contracts_url' => 'admin-portugal-contracts.php',
            'ensure_helper' => __DIR__ . '/portugal_work_contract.php',
            'ensure_fn' => 'portugal_contract_ensure_schema',
            'items' => [
                [
                    'code' => 'pt_inst_1',
                    'name' => 'First installment',
                    'amount' => 700.00,
                    'original_amount' => 1400.00,
                    'when' => 'Paid before the agreed process and services begin',
                ],
                [
                    'code' => 'pt_inst_2',
                    'name' => 'Second installment',
                    'amount' => 1000.00,
                    'original_amount' => 2000.00,
                    'when' => 'Paid once official work-permit or employment-authorization documentation is approved and available for verification',
                ],
                [
                    'code' => 'pt_inst_3',
                    'name' => 'Third installment',
                    'amount' => 700.00,
                    'original_amount' => 1400.00,
                    'when' => 'Paid once the Portugal visa is approved',
                ],
            ],
        ],
    ];
}

function wc_invoice_country(string $key): ?array
{
    $all = wc_invoice_countries();
    return $all[$key] ?? null;
}

function wc_invoice_money(float $amount): float
{
    return round($amount, 2);
}

function wc_invoice_program_total(array $cfg): float
{
    $total = 0.0;
    foreach ($cfg['items'] as $item) {
        $total += (float) $item['amount'];
    }
    return wc_invoice_money($total);
}

function wc_invoice_item(array $cfg, string $code): ?array
{
    foreach ($cfg['items'] as $item) {
        if ($item['code'] === $code) {
            return $item;
        }
    }
    return null;
}

function wc_invoice_ensure_schema(mysqli $conn): void
{
    static $ran = false;
    if ($ran) {
        return;
    }
    $ran = true;

    $conn->query(
        "CREATE TABLE IF NOT EXISTS work_contract_invoices (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          country_key VARCHAR(40) NOT NULL,
          invoice_no VARCHAR(48) NOT NULL,
          contract_id INT UNSIGNED NOT NULL,
          payment_method VARCHAR(40) NOT NULL,
          comment VARCHAR(500) DEFAULT NULL,
          currency CHAR(3) NOT NULL DEFAULT 'EUR',
          total_amount DECIMAL(12,2) NOT NULL,
          recorded_by INT DEFAULT NULL,
          recorded_by_name VARCHAR(120) DEFAULT NULL,
          pdf_path VARCHAR(255) DEFAULT NULL,
          emailed_at DATETIME DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uq_wc_invoice_no (invoice_no),
          KEY idx_wc_country_contract (country_key, contract_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $conn->query(
        "CREATE TABLE IF NOT EXISTS work_contract_invoice_lines (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          invoice_id INT UNSIGNED NOT NULL,
          item_code VARCHAR(40) NOT NULL,
          item_name VARCHAR(255) NOT NULL,
          amount DECIMAL(12,2) NOT NULL,
          PRIMARY KEY (id),
          KEY idx_wc_invoice_id (invoice_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function wc_invoice_ensure_contract_table(mysqli $conn, array $cfg): void
{
    if (!empty($cfg['ensure_helper']) && is_file($cfg['ensure_helper'])) {
        require_once $cfg['ensure_helper'];
        $fn = (string) ($cfg['ensure_fn'] ?? '');
        if ($fn !== '' && function_exists($fn)) {
            $fn($conn);
        }
    }
}

/** @return array<int, float> */
function wc_invoice_paid_totals_map(mysqli $conn, string $countryKey): array
{
    wc_invoice_ensure_schema($conn);
    $map = [];
    $stmt = $conn->prepare('SELECT contract_id, SUM(total_amount) AS paid FROM work_contract_invoices WHERE country_key = ? GROUP BY contract_id');
    if ($stmt) {
        $stmt->bind_param('s', $countryKey);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $map[(int) $row['contract_id']] = wc_invoice_money((float) $row['paid']);
        }
        $stmt->close();
    }
    return $map;
}

/** @return array<string, float> */
function wc_invoice_paid_by_code(mysqli $conn, array $cfg, int $contractId): array
{
    $paid = [];
    foreach ($cfg['items'] as $item) {
        $paid[$item['code']] = 0.0;
    }
    if ($contractId <= 0) {
        return $paid;
    }
    $stmt = $conn->prepare(
        'SELECT l.item_code, COALESCE(SUM(l.amount), 0) AS paid
         FROM work_contract_invoice_lines l
         INNER JOIN work_contract_invoices i ON i.id = l.invoice_id
         WHERE i.country_key = ? AND i.contract_id = ?
         GROUP BY l.item_code'
    );
    if (!$stmt) {
        return $paid;
    }
    $countryKey = (string) $cfg['key'];
    $stmt->bind_param('si', $countryKey, $contractId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $code = (string) $row['item_code'];
        if (isset($paid[$code])) {
            $paid[$code] = wc_invoice_money((float) $row['paid']);
        }
    }
    $stmt->close();
    return $paid;
}

function wc_invoice_summary(mysqli $conn, array $cfg, int $contractId): array
{
    $paidByCode = wc_invoice_paid_by_code($conn, $cfg, $contractId);
    $items = [];
    $paidTotal = 0.0;
    foreach ($cfg['items'] as $item) {
        $due = wc_invoice_money((float) $item['amount']);
        $paid = $paidByCode[$item['code']] ?? 0.0;
        $remaining = wc_invoice_money(max(0, $due - $paid));
        $paidTotal += $paid;
        $items[] = $item + [
            'paid' => $paid,
            'remaining' => $remaining,
            'status' => $remaining <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'due'),
        ];
    }
    $program = wc_invoice_program_total($cfg);

    return [
        'currency' => (string) $cfg['currency'],
        'program_total' => $program,
        'paid_total' => wc_invoice_money($paidTotal),
        'remaining_total' => wc_invoice_money(max(0, $program - $paidTotal)),
        'items' => $items,
    ];
}

/** @return list<array<string, mixed>> */
function wc_invoice_history(mysqli $conn, string $countryKey, int $contractId): array
{
    $stmt = $conn->prepare(
        'SELECT id, invoice_no, payment_method, comment, currency, total_amount, recorded_by_name, emailed_at, created_at
         FROM work_contract_invoices
         WHERE country_key = ? AND contract_id = ?
         ORDER BY id DESC LIMIT 30'
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('si', $countryKey, $contractId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if (!$rows) {
        return [];
    }
    $ids = array_map(static fn ($row) => (int) $row['id'], $rows);
    $in = implode(',', $ids);
    $lines = [];
    $lineRes = $conn->query("SELECT invoice_id, item_name, amount FROM work_contract_invoice_lines WHERE invoice_id IN ($in) ORDER BY id ASC");
    if ($lineRes) {
        while ($line = $lineRes->fetch_assoc()) {
            $lines[(int) $line['invoice_id']][] = $line;
        }
        $lineRes->free();
    }
    foreach ($rows as &$row) {
        $row['lines'] = $lines[(int) $row['id']] ?? [];
    }
    unset($row);
    return $rows;
}

function wc_invoice_fetch_contract(mysqli $conn, array $cfg, int $contractId): ?array
{
    wc_invoice_ensure_contract_table($conn, $cfg);
    $table = (string) $cfg['table'];
    if ($cfg['variant'] !== null) {
        $stmt = $conn->prepare(
            "SELECT id, reference_number, client_name, email, phone, passport_number, status
             FROM `{$table}` WHERE id = ? AND contract_variant = ? LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $variant = (string) $cfg['variant'];
        $stmt->bind_param('is', $contractId, $variant);
    } else {
        $stmt = $conn->prepare(
            "SELECT id, reference_number, client_name, email, phone, passport_number, status
             FROM `{$table}` WHERE id = ? LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $contractId);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function wc_invoice_load(mysqli $conn, string $invoiceNo): ?array
{
    wc_invoice_ensure_schema($conn);
    $invoiceNo = trim($invoiceNo);
    if ($invoiceNo === '') {
        return null;
    }
    $stmt = $conn->prepare('SELECT * FROM work_contract_invoices WHERE invoice_no = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $invoiceNo);
    $stmt->execute();
    $invoice = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$invoice) {
        return null;
    }
    $cfg = wc_invoice_country((string) ($invoice['country_key'] ?? ''));
    if (!$cfg) {
        return null;
    }
    $contract = wc_invoice_fetch_contract($conn, $cfg, (int) $invoice['contract_id']);
    if ($contract) {
        $invoice['client_name'] = $contract['client_name'] ?? '';
        $invoice['email'] = $contract['email'] ?? '';
        $invoice['phone'] = $contract['phone'] ?? '';
        $invoice['reference_number'] = $contract['reference_number'] ?? '';
        $invoice['passport_number'] = $contract['passport_number'] ?? '';
    } else {
        $invoice['client_name'] = '';
        $invoice['email'] = '';
        $invoice['phone'] = '';
        $invoice['reference_number'] = '';
        $invoice['passport_number'] = '';
    }
    $id = (int) $invoice['id'];
    $lineStmt = $conn->prepare('SELECT item_code, item_name, amount FROM work_contract_invoice_lines WHERE invoice_id = ? ORDER BY id ASC');
    $invoice['lines'] = [];
    if ($lineStmt) {
        $lineStmt->bind_param('i', $id);
        $lineStmt->execute();
        $invoice['lines'] = $lineStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $lineStmt->close();
    }
    $invoice['_cfg'] = $cfg;
    return $invoice;
}

function wc_invoice_receipt_data(array $invoice): array
{
    $cfg = $invoice['_cfg'] ?? wc_invoice_country((string) ($invoice['country_key'] ?? ''));
    $name = trim((string) ($invoice['client_name'] ?? ''));
    $method = (string) ($invoice['payment_method'] ?? 'Cash');
    $comment = trim((string) ($invoice['comment'] ?? ''));
    if ($comment !== '') {
        $method .= ' — ' . $comment;
    }
    $items = [];
    foreach ($invoice['lines'] ?? [] as $line) {
        $catalog = is_array($cfg) ? wc_invoice_item($cfg, (string) ($line['item_code'] ?? '')) : null;
        $items[] = [
            'name' => (string) ($line['item_name'] ?? ''),
            'amount' => (float) ($line['amount'] ?? 0),
            'comment' => (string) ($catalog['when'] ?? ''),
        ];
    }

    return [
        'receipt_no' => (string) $invoice['invoice_no'],
        'application_id' => (string) ($invoice['reference_number'] ?: $invoice['contract_id']),
        'customer_name' => $name !== '' ? $name : 'Customer',
        'package_title' => is_array($cfg) ? (string) $cfg['program_title'] : 'Work Contract Agreement',
        'currency' => (string) ($invoice['currency'] ?? ($cfg['currency'] ?? 'EUR')),
        'payment_method' => $method,
        'created_at' => (string) ($invoice['created_at'] ?? date('Y-m-d H:i:s')),
        'total_amount' => (float) ($invoice['total_amount'] ?? 0),
        'items' => $items,
    ];
}

function wc_invoice_write_pdf(array $receiptData): string
{
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('PDF library is not available');
    }
    require_once $autoload;
    require_once __DIR__ . '/receipt_render.php';
    $html = pcvc_render_receipt_html($receiptData);
    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', true);
    $options->set('isHtml5ParserEnabled', true);
    $options->set('chroot', dirname(__DIR__));
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $dir = dirname(__DIR__) . '/receipts';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $file = $dir . '/' . $receiptData['receipt_no'] . '.pdf';
    file_put_contents($file, $dompdf->output());
    return $file;
}

/** @return array{ok:bool,error?:string} */
function wc_invoice_email(array $invoice, string $pdfPath): array
{
    require_once __DIR__ . '/mail_smtp.php';
    $cfg = $invoice['_cfg'] ?? wc_invoice_country((string) ($invoice['country_key'] ?? ''));
    $currency = (string) ($invoice['currency'] ?? ($cfg['currency'] ?? 'EUR'));
    $programTitle = is_array($cfg) ? (string) $cfg['program_title'] : 'Work Contract Agreement';
    $emailTitle = is_array($cfg) ? (string) $cfg['email_title'] : 'Work contract payment receipt';

    $name = trim((string) ($invoice['client_name'] ?? ''));
    $no = (string) $invoice['invoice_no'];
    $total = number_format((float) $invoice['total_amount'], 2);
    $method = htmlspecialchars((string) $invoice['payment_method'], ENT_QUOTES, 'UTF-8');
    $nameEsc = htmlspecialchars($name !== '' ? $name : 'Client', ENT_QUOTES, 'UTF-8');
    $noEsc = htmlspecialchars($no, ENT_QUOTES, 'UTF-8');
    $progEsc = htmlspecialchars($programTitle, ENT_QUOTES, 'UTF-8');
    $titleEsc = htmlspecialchars($emailTitle, ENT_QUOTES, 'UTF-8');
    $curEsc = htmlspecialchars($currency, ENT_QUOTES, 'UTF-8');

    $lineRows = '';
    foreach ($invoice['lines'] ?? [] as $line) {
        $lineRows .= '<tr><td style="padding:6px 0;border-bottom:1px solid #f0f0f0;">'
            . htmlspecialchars((string) $line['item_name'], ENT_QUOTES, 'UTF-8')
            . '</td><td style="padding:6px 0;border-bottom:1px solid #f0f0f0;text-align:right;font-weight:700;">'
            . $curEsc . ' ' . number_format((float) $line['amount'], 2) . '</td></tr>';
    }
    $html = '
    <div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1f2933;max-width:640px;margin:0 auto;">
      <div style="background:#2f5d28;color:#eef5ec;padding:18px 22px;border-radius:10px 10px 0 0;">
        <div style="font-size:11px;letter-spacing:1.5px;text-transform:uppercase;">Parrot Canada Visa Consultant</div>
        <div style="font-size:20px;font-weight:800;margin-top:6px;color:#fff;">' . $titleEsc . '</div>
      </div>
      <div style="border:1px solid #e5e7eb;border-top:0;padding:22px;border-radius:0 0 10px 10px;background:#fff;">
        <p>Dear <strong>' . $nameEsc . '</strong>,</p>
        <p>Thank you for your payment toward the <strong>' . $progEsc . '</strong>. Your official payment receipt is attached as a PDF.</p>
        <table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:13px;">
          <tr><td style="padding:8px 0;color:#6b7280;width:140px;"><strong>Receipt No.</strong></td><td>' . $noEsc . '</td></tr>
          <tr><td style="padding:8px 0;color:#6b7280;"><strong>Program</strong></td><td>' . $progEsc . '</td></tr>
          <tr><td style="padding:8px 0;color:#6b7280;"><strong>Amount paid</strong></td><td style="font-weight:700;">' . $curEsc . ' ' . $total . '</td></tr>
          <tr><td style="padding:8px 0;color:#6b7280;"><strong>Method</strong></td><td>' . $method . '</td></tr>
        </table>
        <table style="width:100%;border-collapse:collapse;font-size:13px;">' . $lineRows . '</table>
        <p style="font-size:12px;color:#6b7280;margin-top:16px;">Please keep this receipt for your records.</p>
      </div>
    </div>';

    return sendSMTPMailDetailed(
        (string) $invoice['email'],
        $programTitle . ' Receipt – ' . $no,
        $html,
        [['path' => $pdfPath, 'name' => $no . '.pdf']]
    );
}

/**
 * @param array<string, float|int|string> $amounts
 * @return array{invoice_no:string,total:float,currency:string,emailed:bool,email_error:string}
 */
function wc_invoice_record(mysqli $conn, array $cfg, int $contractId, array $amounts, string $method, string $comment, bool $sendEmail): array
{
    wc_invoice_ensure_schema($conn);
    wc_invoice_ensure_contract_table($conn, $cfg);

    $allowedMethods = ['Cash', 'Bank Transfer', 'Mobile Money'];
    if (!in_array($method, $allowedMethods, true)) {
        throw new InvalidArgumentException('Choose a payment method');
    }
    $comment = trim($comment);
    $comment = function_exists('mb_substr') ? mb_substr($comment, 0, 500) : substr($comment, 0, 500);

    $lines = [];
    foreach ($cfg['items'] as $item) {
        $amount = wc_invoice_money((float) ($amounts[$item['code']] ?? 0));
        if ($amount <= 0) {
            continue;
        }
        $lines[] = [
            'code' => $item['code'],
            'name' => $item['name'],
            'amount' => $amount,
            'due' => wc_invoice_money((float) $item['amount']),
        ];
    }
    if (!$lines) {
        throw new InvalidArgumentException('Enter an amount for at least one installment');
    }

    $currency = (string) $cfg['currency'];
    $countryKey = (string) $cfg['key'];
    $table = (string) $cfg['table'];

    $conn->begin_transaction();
    try {
        if ($cfg['variant'] !== null) {
            $lock = $conn->prepare("SELECT id, client_name, email, reference_number FROM `{$table}` WHERE id = ? AND contract_variant = ? LIMIT 1 FOR UPDATE");
            if (!$lock) {
                throw new RuntimeException('Could not open the contract');
            }
            $variant = (string) $cfg['variant'];
            $lock->bind_param('is', $contractId, $variant);
        } else {
            $lock = $conn->prepare("SELECT id, client_name, email, reference_number FROM `{$table}` WHERE id = ? LIMIT 1 FOR UPDATE");
            if (!$lock) {
                throw new RuntimeException('Could not open the contract');
            }
            $lock->bind_param('i', $contractId);
        }
        $lock->execute();
        $contract = $lock->get_result()->fetch_assoc();
        $lock->close();
        if (!$contract) {
            throw new InvalidArgumentException('Contract not found');
        }

        $already = wc_invoice_paid_by_code($conn, $cfg, $contractId);
        foreach ($lines as $line) {
            $paid = $already[$line['code']] ?? 0.0;
            if (($paid + $line['amount']) - $line['due'] > 0.009) {
                $left = wc_invoice_money(max(0, $line['due'] - $paid));
                throw new InvalidArgumentException($line['name'] . ' can take at most ' . $currency . ' ' . number_format($left, 2));
            }
        }

        $total = 0.0;
        foreach ($lines as $line) {
            $total += $line['amount'];
        }
        $total = wc_invoice_money($total);

        require_once __DIR__ . '/payment_receipt_recorded_by.php';
        $admin = pcvc_receipt_admin_from_session($conn);
        $recordedBy = $admin['id'] > 0 ? (int) $admin['id'] : 0;
        $recordedName = $admin['name'] !== '' ? $admin['name'] : '';

        $invoiceNo = '';
        $invoiceId = 0;
        for ($try = 0; $try < 5; $try++) {
            $invoiceNo = (string) $cfg['prefix'] . date('Ymd-His') . '-' . random_int(100, 999);
            $ins = $conn->prepare(
                'INSERT INTO work_contract_invoices
                 (country_key, invoice_no, contract_id, payment_method, comment, currency, total_amount, recorded_by, recorded_by_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            if (!$ins) {
                throw new RuntimeException('Could not save the invoice');
            }
            $ins->bind_param('ssisssdis', $countryKey, $invoiceNo, $contractId, $method, $comment, $currency, $total, $recordedBy, $recordedName);
            $ok = $ins->execute();
            $err = $ins->errno;
            $invoiceId = (int) $ins->insert_id;
            $ins->close();
            if ($ok) {
                break;
            }
            if ($err !== 1062) {
                throw new RuntimeException('Could not save the invoice');
            }
            $invoiceNo = '';
        }
        if ($invoiceNo === '' || $invoiceId <= 0) {
            throw new RuntimeException('Could not assign an invoice number');
        }

        $lineIns = $conn->prepare('INSERT INTO work_contract_invoice_lines (invoice_id, item_code, item_name, amount) VALUES (?, ?, ?, ?)');
        if (!$lineIns) {
            throw new RuntimeException('Could not save invoice items');
        }
        foreach ($lines as $line) {
            $lineIns->bind_param('issd', $invoiceId, $line['code'], $line['name'], $line['amount']);
            if (!$lineIns->execute()) {
                $lineIns->close();
                throw new RuntimeException('Could not save invoice items');
            }
        }
        $lineIns->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    $saved = wc_invoice_load($conn, $invoiceNo);
    $pdfPath = '';
    $emailed = false;
    $emailError = '';
    if ($saved) {
        try {
            $pdfPath = wc_invoice_write_pdf(wc_invoice_receipt_data($saved));
            $rel = 'receipts/' . basename($pdfPath);
            $upd = $conn->prepare('UPDATE work_contract_invoices SET pdf_path = ? WHERE id = ?');
            if ($upd) {
                $id = (int) $saved['id'];
                $upd->bind_param('si', $rel, $id);
                $upd->execute();
                $upd->close();
            }
        } catch (Throwable $pdfErr) {
            error_log('work contract invoice pdf: ' . $pdfErr->getMessage());
            $emailError = 'Invoice saved. The PDF could not be created.';
        }

        $email = trim((string) ($saved['email'] ?? ''));
        if ($sendEmail) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emailError = 'Invoice saved, but client has no valid email address on the contract.';
            } elseif ($pdfPath !== '' && is_file($pdfPath)) {
                $mailResult = wc_invoice_email($saved, $pdfPath);
                $emailed = !empty($mailResult['ok']);
                if ($emailed) {
                    $mark = $conn->prepare('UPDATE work_contract_invoices SET emailed_at = NOW() WHERE invoice_no = ?');
                    if ($mark) {
                        $mark->bind_param('s', $invoiceNo);
                        $mark->execute();
                        $mark->close();
                    }
                    $emailError = '';
                } else {
                    $emailError = 'Invoice saved, but email failed: ' . (string) ($mailResult['error'] ?? 'SMTP error');
                }
            } elseif ($emailError === '') {
                $emailError = 'Invoice saved, but email could not be sent.';
            }
        }
    }

    return [
        'invoice_no' => $invoiceNo,
        'total' => $total,
        'currency' => $currency,
        'emailed' => $emailed,
        'email_error' => $emailError,
    ];
}

/** @return array{ok:bool,message:string} */
function wc_invoice_resend_email(mysqli $conn, string $invoiceNo): array
{
    $saved = wc_invoice_load($conn, $invoiceNo);
    if (!$saved) {
        return ['ok' => false, 'message' => 'Invoice not found.'];
    }
    $email = trim((string) ($saved['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message' => 'Client does not have a valid email address on this contract.'];
    }
    $pdfPath = '';
    if (!empty($saved['pdf_path'])) {
        $candidate = dirname(__DIR__) . '/' . ltrim((string) $saved['pdf_path'], '/');
        if (is_file($candidate)) {
            $pdfPath = $candidate;
        }
    }
    if ($pdfPath === '') {
        try {
            $pdfPath = wc_invoice_write_pdf(wc_invoice_receipt_data($saved));
            $rel = 'receipts/' . basename($pdfPath);
            $upd = $conn->prepare('UPDATE work_contract_invoices SET pdf_path = ? WHERE id = ?');
            if ($upd) {
                $id = (int) $saved['id'];
                $upd->bind_param('si', $rel, $id);
                $upd->execute();
                $upd->close();
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not generate receipt PDF: ' . $e->getMessage()];
        }
    }
    $res = wc_invoice_email($saved, $pdfPath);
    if (!empty($res['ok'])) {
        $mark = $conn->prepare('UPDATE work_contract_invoices SET emailed_at = NOW() WHERE invoice_no = ?');
        if ($mark) {
            $mark->bind_param('s', $invoiceNo);
            $mark->execute();
            $mark->close();
        }
        return ['ok' => true, 'message' => 'Invoice ' . $invoiceNo . ' emailed to ' . $email . '.'];
    }
    return ['ok' => false, 'message' => 'Could not send email: ' . (string) ($res['error'] ?? 'SMTP error')];
}
