<?php
declare(strict_types=1);

function qatar_work_contract_ensure_schema(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS qatar_work_contracts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            contract_token CHAR(32) NOT NULL,
            reference_number VARCHAR(40) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            client_name VARCHAR(255) DEFAULT NULL,
            passport_number VARCHAR(80) DEFAULT NULL,
            nationality VARCHAR(120) DEFAULT NULL,
            phone VARCHAR(80) DEFAULT NULL,
            email VARCHAR(255) DEFAULT NULL,
            agreement_date DATE DEFAULT NULL,
            signature_image MEDIUMTEXT,
            pdf_path VARCHAR(255) DEFAULT NULL,
            sent_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            signed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_qatar_work_token (contract_token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function qatar_work_contract_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function qatar_work_contract_image(string $path): string
{
    if (!is_file($path)) {
        return '';
    }
    $raw = (string) file_get_contents($path);
    if ($raw === '') {
        return '';
    }

    return 'data:image/png;base64,' . base64_encode($raw);
}

function qatar_work_contract_today(): string
{
    return (new DateTime('now', new DateTimeZone('Africa/Kigali')))->format('Y-m-d');
}

/**
 * @param array<string, mixed> $row
 */
function qatar_work_contract_field(string $key, array $row, bool $live, string $placeholder, string $type = 'text'): string
{
    $value = trim((string) ($row[$key] ?? ''));
    if ($key === 'agreement_date' && $value === '') {
        $value = qatar_work_contract_today();
    }
    if (!$live) {
        if ($key === 'agreement_date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $day = DateTime::createFromFormat('Y-m-d', $value);
            $value = $day instanceof DateTime ? $day->format('j F Y') : $value;
        }

        return '<span class="qt-value">' . qatar_work_contract_h($value !== '' ? $value : '—') . '</span>';
    }
    $inputType = $type === 'date' ? 'date' : ($type === 'email' ? 'email' : 'text');

    return '<input class="qt-field" id="' . qatar_work_contract_h($key) . '" type="' . $inputType . '" value="' . qatar_work_contract_h($value) . '" placeholder="' . qatar_work_contract_h($placeholder) . '">';
}

function qatar_work_contract_css(): string
{
    return <<<'CSS'
.qt { color: #111; font-family: "Times New Roman", Times, serif; font-size: 12pt; line-height: 1.45; }
.qt-letterhead { display:block; width:100%; height:auto; margin:0 0 12pt 0; }
.qt-footer { display:block; width:100%; height:auto; margin:18pt 0 0 0; }
.qt-title { text-align:center; color:#2f5d28; font-size:16pt; font-weight:700; margin:4pt 0 12pt; text-transform:uppercase; }
.qt-intro { margin:0 0 12pt; text-align:justify; }
.qt h2 { color:#2f5d28; font-size:12.5pt; margin:14pt 0 6pt; }
.qt p { margin:0 0 8pt; text-align:justify; }
.qt-box { border:1.5pt solid #2f5d28; background:#f3f8f1; padding:10pt 12pt; margin:8pt 0 12pt; border-radius:4px; }
.qt-label { display:block; color:#2f5d28; font-weight:700; font-size:10.5pt; margin:6pt 0 2pt; }
.qt-grid { width:100%; border-collapse:collapse; }
.qt-grid td { width:50%; vertical-align:top; padding:2pt 8pt 2pt 0; }
.qt-pack { width:100%; border-collapse:collapse; margin:8pt 0; }
.qt-pack th, .qt-pack td { border:1px solid #333; padding:6pt 8pt; text-align:left; font-size:11pt; }
.qt-pack th { background:#eef5ec; color:#2f5d28; }
.qt-sign { width:100%; border-collapse:collapse; margin-top:12pt; page-break-inside:avoid; }
.qt-sign td { width:50%; vertical-align:top; padding:8pt 10pt 0 0; }
.qt-sign td + td { border-left:1px solid #c9dbc4; padding-left:12pt; }
.qt-sign h3 { color:#2f5d28; margin:0 0 8pt; font-size:12pt; text-transform:uppercase; }
img.qt-sig { height:56px; max-width:200px; display:block; margin:4pt 0 8pt; }
img.qt-stamp { height:90px; max-width:160px; display:block; margin:4pt 0 8pt; }
canvas.qt-pad { display:block; width:100%; height:110px; border:1px dashed #2f5d28; border-radius:6px; background:#fff; touch-action:none; }
input.qt-field { width:100%; box-sizing:border-box; margin-top:2px; border:1px solid #c9dbc4; border-radius:6px; background:#fff; padding:8px 10px; font:inherit; color:#111; border-bottom:2px solid #2f5d28; }
.qt-value { display:inline-block; min-width:120px; border-bottom:1px solid #2f5d28; font-weight:700; padding-bottom:1px; }
.qt-meta { color:#555; font-size:10pt; margin:0 0 8pt; text-align:center; }
CSS;
}

/**
 * @param array<string, mixed> $row
 */
function qatar_work_contract_html(array $row, bool $live): string
{
    $root = dirname(__DIR__);
    $letterhead = qatar_work_contract_image($root . '/assets/qatar-contract/letterhead.png');
    $footer = qatar_work_contract_image($root . '/assets/qatar-contract/letter-footer.png');
    $sig = qatar_work_contract_image($root . '/admin/signature-manager.png');
    $stamp = qatar_work_contract_image($root . '/admin/employer-signature.png');

    $companySign = '';
    if ($sig !== '') {
        $companySign .= '<img class="qt-sig" alt="Company signature" src="' . $sig . '">';
    }
    if ($stamp !== '') {
        $companySign .= '<img class="qt-stamp" alt="Company stamp" src="' . $stamp . '">';
    }

    $clientSign = '';
    $drawn = (string) ($row['signature_image'] ?? '');
    if (str_starts_with($drawn, 'data:image/png;base64,')) {
        $clientSign = '<img class="qt-sig" alt="Client signature" src="' . qatar_work_contract_h($drawn) . '">';
    }
    if ($live) {
        $clientSign .= '<canvas class="qt-pad" id="clientPad"></canvas>';
    } elseif ($clientSign === '') {
        $clientSign = '<span class="qt-value">—</span>';
    }

    $ref = trim((string) ($row['reference_number'] ?? ''));
    $f = static function (string $key, string $placeholder, string $type = 'text') use ($row, $live): string {
        return qatar_work_contract_field($key, $row, $live, $placeholder, $type);
    };

    $html = '<article class="qt">';
    if ($letterhead !== '') {
        $html .= '<img class="qt-letterhead" alt="Parrot Canada Visa Consultant Company" src="' . $letterhead . '">';
    }
    $html .= '<h1 class="qt-title">Work in Qatar – Service Agreement</h1>';
    $html .= '<p class="qt-meta">Reference: ' . qatar_work_contract_h($ref !== '' ? $ref : '—') . '</p>';
    $html .= '<p class="qt-intro">This agreement is between <strong>PARROT CANADA VISA CONSULTANT CO. LTD.</strong> (the Company) and the undersigned applicant (the Client).</p>';

    $html .= '<h2>1. Client information</h2>';
    $html .= '<div class="qt-box">';
    $html .= '<span class="qt-label">Full name</span>' . $f('client_name', 'Full name');
    $html .= '<table class="qt-grid"><tr><td><span class="qt-label">Passport number</span>' . $f('passport_number', 'Passport number') . '</td>';
    $html .= '<td><span class="qt-label">Nationality</span>' . $f('nationality', 'Nationality') . '</td></tr></table>';
    $html .= '<table class="qt-grid"><tr><td><span class="qt-label">Telephone</span>' . $f('phone', 'Telephone') . '</td>';
    $html .= '<td><span class="qt-label">Email</span>' . $f('email', 'Email', 'email') . '</td></tr></table>';
    $html .= '<span class="qt-label">Agreement date</span>' . $f('agreement_date', 'Date', 'date');
    $html .= '</div>';

    $html .= '<h2>2. Scope of services</h2>';
    $html .= '<p>Employment application and placement assistance, work visa documentation support, flight ticket to Qatar and pre-departure guidance.</p>';

    $html .= '<h2>3. Package and payment schedule</h2>';
    $html .= '<table class="qt-pack"><thead><tr><th>Milestone</th><th>Amount</th></tr></thead><tbody>';
    $html .= '<tr><td>Initial payment – before starting the process</td><td><strong>USD 1,000</strong></td></tr>';
    $html .= '<tr><td>After official work visa approval</td><td><strong>USD 2,000</strong></td></tr>';
    $html .= '<tr><td>Total package (including flight ticket)</td><td><strong>USD 3,000</strong></td></tr>';
    $html .= '</tbody></table>';

    $html .= '<h2>4. Refund policy</h2>';
    $html .= '<p>The initial $1,000 USD is fully refundable without deductions if the work visa is not approved. The remaining $2,000 USD is payable only after official work visa approval.</p>';

    $html .= '<h2>5. Responsibilities and legal conditions</h2>';
    $html .= '<p>The Client shall provide genuine and accurate documents and cooperate throughout the process. Visa decisions rest with the competent authorities. No prohibited recruitment fees may be collected; all payments are subject to applicable recruitment, employment and immigration laws.</p>';

    $html .= '<h2>6. Signatures</h2>';
    $html .= '<p>Both parties acknowledge and accept the terms of this agreement.</p>';
    if ($live) {
        $dateLine = '<span class="qt-value">The date entered above</span>';
        $clientLine = '<span class="qt-value">The name entered above</span>';
    } else {
        $dateLine = qatar_work_contract_field('agreement_date', $row, false, 'Date', 'date');
        $clientLine = qatar_work_contract_field('client_name', $row, false, 'Full name');
    }
    $html .= '<table class="qt-sign"><tr>';
    $html .= '<td><h3>For the Company</h3><p><strong>Dr. Jean Pierre Twajamahoro</strong><br>Owner &amp; Managing Director</p>' . $companySign . '<p><span class="qt-label">Date</span> ' . $dateLine . '</p></td>';
    $html .= '<td><h3>Client</h3><p>' . $clientLine . '</p>' . $clientSign . '<p><span class="qt-label">Date</span> ' . $dateLine . '</p></td>';
    $html .= '</tr></table>';

    if ($footer !== '') {
        $html .= '<img class="qt-footer" alt="Providing Best Study and Travel Abroad Services" src="' . $footer . '">';
    }
    $html .= '</article>';

    return $html;
}

function qatar_work_contract_pdf(mysqli $conn, int $id): string
{
    $stmt = $conn->prepare('SELECT * FROM qatar_work_contracts WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return '';
    }
    if (!is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
        return '';
    }
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $html = '<html><head><meta charset="UTF-8"><style>body{margin:0;}@page{margin:14mm;}' . qatar_work_contract_css() . '</style></head><body>'
        . qatar_work_contract_html($row, false) . '</body></html>';
    $dir = dirname(__DIR__) . '/uploads/qatar-work-contracts';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $relative = 'uploads/qatar-work-contracts/qatar-' . $id . '.pdf';
    $dompdf = new Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'Times-Roman']);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4');
    $dompdf->render();
    file_put_contents(dirname(__DIR__) . '/' . $relative, $dompdf->output());
    $save = $conn->prepare('UPDATE qatar_work_contracts SET pdf_path = ? WHERE id = ?');
    if ($save) {
        $save->bind_param('si', $relative, $id);
        $save->execute();
        $save->close();
    }

    return $relative;
}
