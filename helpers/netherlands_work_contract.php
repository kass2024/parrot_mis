<?php
declare(strict_types=1);

/**
 * Netherlands Work Recruitment Service Agreements (Standard + Sponsored variants).
 * Aligned with:
 *  - "Parrot Netherlands Organised Contract.docx" (variant: 'standard')
 *  - "Sponsored Parrot Netherlands Organised Contract.docx" (variant: 'sponsored')
 */

function netherlands_work_contract_ensure_schema(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS netherlands_work_contracts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            contract_token CHAR(32) NOT NULL,
            contract_variant VARCHAR(32) NOT NULL DEFAULT 'standard',
            reference_number VARCHAR(40) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            client_name VARCHAR(255) DEFAULT NULL,
            passport_number VARCHAR(80) DEFAULT NULL,
            nationality VARCHAR(120) DEFAULT NULL,
            phone VARCHAR(80) DEFAULT NULL,
            email VARCHAR(255) DEFAULT NULL,
            partner_company VARCHAR(255) DEFAULT NULL,
            agreement_date DATE DEFAULT NULL,
            signature_image MEDIUMTEXT,
            pdf_path VARCHAR(255) DEFAULT NULL,
            sent_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            signed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_netherlands_work_token (contract_token),
            KEY idx_netherlands_work_variant (contract_variant)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function netherlands_work_contract_variant(array $row): string
{
    return (($row['contract_variant'] ?? '') === 'sponsored') ? 'sponsored' : 'standard';
}

function netherlands_work_contract_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function netherlands_work_contract_image(string $path): string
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

function netherlands_work_contract_today(): string
{
    return (new DateTime('now', new DateTimeZone('Africa/Kigali')))->format('Y-m-d');
}

function netherlands_work_contract_format_date(string $value): string
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        return $value;
    }
    $day = DateTime::createFromFormat('Y-m-d', $value);
    if (!$day instanceof DateTime) {
        return $value;
    }

    return $day->format('j F Y');
}

function netherlands_work_contract_field(string $key, array $row, bool $live, string $placeholder, string $type = 'text'): string
{
    $value = trim((string) ($row[$key] ?? ''));
    if ($key === 'agreement_date' && $value === '') {
        $value = netherlands_work_contract_today();
    }
    if (!$live) {
        if ($key === 'agreement_date') {
            $value = $value !== '' ? netherlands_work_contract_format_date($value) : '';
        }

        return '<span class="nl-value">' . netherlands_work_contract_h($value !== '' ? $value : '—') . '</span>';
    }
    $inputType = $type === 'date' ? 'date' : ($type === 'email' ? 'email' : 'text');

    return '<input class="nl-field" id="' . netherlands_work_contract_h($key) . '" type="' . $inputType . '" value="' . netherlands_work_contract_h($value) . '" placeholder="' . netherlands_work_contract_h($placeholder) . '">';
}

function netherlands_work_contract_css(): string
{
    return <<<'CSS'
.nl { color:#111; font-family:"Times New Roman",Times,serif; font-size:11.5pt; line-height:1.45; }
.nl-letterhead { display:block; width:100%; height:auto; margin:0 0 12pt 0; }
.nl-footer { display:block; width:100%; height:auto; margin:18pt 0 0 0; }
.nl-company { text-align:center; color:#2f5d28; font-size:12pt; font-weight:700; margin:0 0 2pt; letter-spacing:.02em; }
.nl-title { text-align:center; color:#2f5d28; font-size:15pt; font-weight:700; margin:4pt 0 10pt; text-transform:uppercase; }
.nl h2 { color:#2f5d28; font-size:12pt; margin:13pt 0 5pt; }
.nl p { margin:0 0 7pt; text-align:justify; }
.nl-box { border:1.5pt solid #2f5d28; background:#f3f8f1; padding:10pt 12pt; margin:8pt 0 12pt; border-radius:4px; }
.nl-label { display:block; color:#2f5d28; font-weight:700; font-size:10.5pt; margin:6pt 0 2pt; }
.nl-grid { width:100%; border-collapse:collapse; }
.nl-grid td { width:50%; vertical-align:top; padding:2pt 8pt 2pt 0; }
.nl-pack { width:100%; border-collapse:collapse; margin:8pt 0; }
.nl-pack th, .nl-pack td { border:1px solid #333; padding:6pt 8pt; text-align:left; font-size:10.5pt; }
.nl-pack th { background:#eef5ec; color:#2f5d28; }
.nl-sign { width:100%; border-collapse:collapse; margin-top:12pt; page-break-inside:avoid; }
.nl-sign td { width:50%; vertical-align:top; padding:8pt 10pt 0 0; }
.nl-sign td + td { border-left:1px solid #c9dbc4; padding-left:12pt; }
.nl-sign h3 { color:#2f5d28; margin:0 0 8pt; font-size:11.5pt; text-transform:uppercase; }
img.nl-sig { height:56px; max-width:200px; display:block; margin:4pt 0 8pt; }
img.nl-stamp { height:90px; max-width:160px; display:block; margin:4pt 0 8pt; }
canvas.nl-pad { display:block; width:100%; height:110px; border:1px dashed #2f5d28; border-radius:6px; background:#fff; touch-action:none; }
input.nl-field { width:100%; box-sizing:border-box; margin-top:2px; border:1px solid #c9dbc4; border-radius:6px; background:#fff; padding:8px 10px; font:inherit; color:#111; border-bottom:2px solid #2f5d28; }
.nl-value { display:inline-block; min-width:120px; border-bottom:1px solid #2f5d28; font-weight:700; padding-bottom:1px; }
.nl-meta { color:#555; font-size:10pt; margin:0 0 8pt; text-align:center; }
CSS;
}

function netherlands_work_contract_html(array $row, bool $live): string
{
    $root = dirname(__DIR__);
    $variant = netherlands_work_contract_variant($row);
    $isSponsored = ($variant === 'sponsored');

    $letterhead = netherlands_work_contract_image($root . '/assets/qatar-contract/letterhead.png');
    $footer = netherlands_work_contract_image($root . '/assets/qatar-contract/letter-footer.png');
    $managerSig = netherlands_work_contract_image($root . '/admin/signature-manager.png');
    $stamp = netherlands_work_contract_image($root . '/admin/employer-signature.png');

    $reference = trim((string) ($row['reference_number'] ?? ''));
    if ($reference === '') {
        $reference = ($isSponsored ? 'NLS-' : 'NL-') . date('Ymd');
    }

    $signDateText = trim((string) ($row['agreement_date'] ?? ''));
    if ($signDateText === '') {
        $signDateText = netherlands_work_contract_today();
    }
    $signDateFormatted = netherlands_work_contract_format_date($signDateText);

    $clientSigHtml = '';
    $drawn = (string) ($row['signature_image'] ?? '');
    if (str_starts_with($drawn, 'data:image/png;base64,')) {
        $clientSigHtml = '<img class="nl-sig" alt="Client signature" src="' . $drawn . '">';
    } elseif ($live) {
        $clientSigHtml = '<canvas id="clientPad" class="nl-pad" width="420" height="110"></canvas>';
    } else {
        $clientSigHtml = '<span class="nl-value">&nbsp;</span>';
    }

    $title = $isSponsored
        ? 'WORK IN POLAND — RECRUITMENT SERVICE AGREEMENT'
        : 'WORK IN THE NETHERLANDS — RECRUITMENT SERVICE AGREEMENT';
    $companyLabel = $isSponsored ? 'Polish company' : 'Netherlands company';
    $companyPlaceholder = $isSponsored ? 'Polish company name (optional)' : 'Netherlands company name (optional)';

    $html = '<div class="nl">';
    if ($letterhead !== '') {
        $html .= '<img class="nl-letterhead" alt="Parrot Canada Visa Consultant Company" src="' . $letterhead . '">';
    }
    $html .= '<div class="nl-company">PARROT CANADA VISA CONSULTANT CO. LTD.</div>';
    $html .= '<h1 class="nl-title">' . netherlands_work_contract_h($title) . '</h1>';
    $html .= '<div class="nl-meta">Reference: <strong>' . netherlands_work_contract_h($reference) . '</strong> &nbsp;|&nbsp; Agreement Date: ' . netherlands_work_contract_field('agreement_date', $row, $live, 'YYYY-MM-DD', 'date') . '</div>';

    $html .= '<h2>1. PARTIES TO THE AGREEMENT</h2>';
    $html .= '<div class="nl-box">';
    $html .= '<p style="margin:0 0 6pt;"><strong>Service provider:</strong> Parrot Canada Visa Consultant Co. Ltd. ("Parrot")</p>';
    $html .= '<table class="nl-grid"><tr>';
    $html .= '<td><span class="nl-label">Client full name *</span>' . netherlands_work_contract_field('client_name', $row, $live, 'Full legal name') . '</td>';
    $html .= '<td><span class="nl-label">Passport number *</span>' . netherlands_work_contract_field('passport_number', $row, $live, 'Passport number') . '</td>';
    $html .= '</tr><tr>';
    $html .= '<td><span class="nl-label">Nationality *</span>' . netherlands_work_contract_field('nationality', $row, $live, 'Nationality') . '</td>';
    $html .= '<td><span class="nl-label">Phone *</span>' . netherlands_work_contract_field('phone', $row, $live, 'Phone / WhatsApp') . '</td>';
    $html .= '</tr><tr>';
    $html .= '<td><span class="nl-label">Email *</span>' . netherlands_work_contract_field('email', $row, $live, 'client@example.com', 'email') . '</td>';
    $html .= '<td><span class="nl-label">' . netherlands_work_contract_h($companyLabel) . '</span>' . netherlands_work_contract_field('partner_company', $row, $live, $companyPlaceholder) . '</td>';
    $html .= '</tr></table>';
    $html .= '</div>';

    if ($isSponsored) {
        $html .= '<h2>2. PURPOSE AND SCOPE</h2>';
        $html .= '<p>Parrot assists the client with recruitment coordination, document preparation and liaison with the Polish company. Employment, work authorization and visa decisions remain subject to the employer and competent authorities. No approval or job placement is guaranteed.</p>';

        $html .= '<h2>3. PROPOSED FEES AND PAYMENT SCHEDULE</h2>';
        $html .= '<p>The proposed total package is <strong>EUR 3,500</strong>, payable in three installments, subject to the legal safeguards in section 5.</p>';
        $html .= '<table class="nl-pack"><thead><tr><th>Recipient</th><th>Payment milestone</th><th>Amount</th></tr></thead><tbody>';
        $html .= '<tr><td>Parrot</td><td>Before starting the process</td><td><strong>EUR 1,000</strong></td></tr>';
        $html .= '<tr><td>Parrot</td><td>After official work permit approval</td><td><strong>EUR 1,500</strong></td></tr>';
        $html .= '<tr><td>Parrot</td><td>Only after visa approval</td><td><strong>EUR 1,000</strong></td></tr>';
        $html .= '<tr><td><strong>TOTAL PACKAGE</strong></td><td>Three installments; subject to section 5</td><td><strong>EUR 3,500</strong></td></tr>';
        $html .= '</tbody></table>';
        $html .= '<p>Payments are due only at the milestones stated above. No unauthorized salary deduction is permitted.</p>';

        $html .= '<h2>4. REFUND CONDITIONS</h2>';
        $html .= '<p>If the work permit is refused, the initial EUR 1,000 shall be refunded in full. If the work permit is approved but the visa is refused, retention of any payment is limited to lawful, documented services actually performed and permitted by applicable law. The EUR 1,000 visa-stage installment is not payable if the visa is refused.</p>';

        $html .= '<h2>5. LEGAL SAFEGUARDS AND WORK PERMIT VALIDITY</h2>';
        $html .= '<p>No fee may be charged to the client for job placement or recruitment where prohibited by applicable law. Any prohibited fee is not payable and must be refunded if collected. Before any payment, the parties must confirm the lawful nature of each fee, the services covered, and the identity of the recipient. The Polish company must separately confirm its obligations in writing.</p>';
        $html .= '<p>A work permit may be used again only if the competent Polish authorities confirm that it remains valid for the same worker, employer and employment and may lawfully be used for a subsequent visa application. Reuse is not guaranteed and does not independently justify retaining a fee.</p>';
    } else {
        $html .= '<h2>2. PURPOSE AND SCOPE</h2>';
        $html .= '<p>Parrot assists the client with recruitment coordination, document preparation and liaison with the Netherlands company. Employment, work authorization and visa decisions remain subject to the employer and competent authorities. No approval or job placement is guaranteed.</p>';

        $html .= '<h2>3. PROPOSED FEES AND PAYMENT SCHEDULE</h2>';
        $html .= '<p>The proposed total is <strong>EUR 3,500</strong>, comprising <strong>EUR 1,500</strong> for Parrot and <strong>EUR 2,000</strong> for the Netherlands company, subject to the legal safeguards in section 5.</p>';
        $html .= '<table class="nl-pack"><thead><tr><th>Recipient</th><th>Payment milestone</th><th>Amount</th></tr></thead><tbody>';
        $html .= '<tr><td>Parrot</td><td>Before starting the process</td><td><strong>EUR 500</strong></td></tr>';
        $html .= '<tr><td>Parrot</td><td>Only after visa approval</td><td><strong>EUR 1,000</strong></td></tr>';
        $html .= '<tr><td>Netherlands company</td><td>Over 12 months after arrival in the Netherlands</td><td><strong>EUR 2,000</strong></td></tr>';
        $html .= '<tr><td><strong>Total Parrot fees</strong></td><td>Two installments</td><td><strong>EUR 1,500</strong></td></tr>';
        $html .= '<tr><td><strong>TOTAL PACKAGE</strong></td><td>Subject to section 5</td><td><strong>EUR 3,500</strong></td></tr>';
        $html .= '</tbody></table>';
        $html .= '<p>No payment to the Netherlands company is due before arrival. Any lawful installment schedule must be separately confirmed in writing. No unauthorized salary deduction is permitted.</p>';

        $html .= '<h2>4. REFUND CONDITIONS</h2>';
        $html .= '<p>If the work permit is refused, the initial EUR 500 shall be refunded in full. If the work permit is approved but the visa is refused, the proposed EUR 500 non-refund condition applies only to lawful, documented services actually performed and only to the extent permitted by applicable law. The EUR 1,000 balance is not payable if the visa is refused.</p>';

        $html .= '<h2>5. LEGAL SAFEGUARDS AND WORK PERMIT VALIDITY</h2>';
        $html .= '<p>No fee may be charged to the client for job placement or recruitment where prohibited by applicable law. Any prohibited fee is not payable and must be refunded if collected. Before any payment, the parties must confirm the lawful nature of each fee, the services covered, and the identity of the recipient. The Netherlands company must separately confirm its obligations in writing.</p>';
        $html .= '<p>A work permit may be used again only if the competent Dutch authorities confirm that it remains valid for the same worker, employer and employment and may lawfully be used for a subsequent visa application. Reuse is not guaranteed and does not independently justify retaining a fee.</p>';
    }

    $html .= '<h2>6. RESPONSIBILITIES OF THE PARTIES</h2>';
    $html .= '<p>Parrot shall communicate material updates, provide receipts for payments, protect client documents and explain the applicable process. The client shall provide genuine and complete documents, respond promptly to requests and comply with lawful immigration and employment requirements.</p>';

    $html .= '<h2>7. EMPLOYMENT AND THIRD-PARTY CONDITIONS</h2>';
    $html .= '<p>The employer shall provide a separate written employment agreement specifying the job, salary, working hours and any accommodation or other benefits. This agreement does not replace that employment contract. Government fees and other expenses, if applicable, must be disclosed and agreed in writing before being incurred.</p>';

    $html .= '<h2>8. TERMINATION AND DISPUTE RESOLUTION</h2>';
    $html .= '<p>Either party may terminate this agreement by written notice. Any refund or outstanding amount shall be determined under sections 4 and 5 and applicable mandatory law. The parties shall first seek an amicable resolution of disputes without restricting the client’s statutory rights or access to competent authorities.</p>';

    $html .= '<h2>9. DECLARATION AND SIGNATURES</h2>';
    $html .= '<p>By signing, the parties acknowledge that they have read and understood this agreement, including the payment milestones, refund conditions and legal safeguards. Each party shall receive a signed copy.</p>';

    $html .= '<table class="nl-sign"><tr>';
    $html .= '<td><h3>CLIENT</h3>';
    $html .= '<p><strong>Full name:</strong> ' . netherlands_work_contract_h(trim((string) ($row['client_name'] ?? '')) ?: 'As entered above') . '</p>';
    $html .= '<p><strong>Signature:</strong></p>' . $clientSigHtml;
    $html .= '<p><strong>Date:</strong> ' . netherlands_work_contract_h($signDateFormatted) . '</p></td>';

    $html .= '<td><h3>FOR PARROT CANADA VISA CONSULTANT CO. LTD.</h3>';
    $html .= '<p><strong>Authorized representative:</strong> Dr. Jean Pierre Twajamahoro<br><span style="font-size:10pt;color:#444;">Owner &amp; Managing Director</span></p>';
    $html .= '<p><strong>Signature:</strong></p>';
    if ($managerSig !== '') {
        $html .= '<img class="nl-sig" alt="Authorized signature" src="' . $managerSig . '">';
    }
    if ($stamp !== '') {
        $html .= '<img class="nl-stamp" alt="Company stamp" src="' . $stamp . '">';
    }
    $html .= '<p><strong>Date:</strong> ' . netherlands_work_contract_h($signDateFormatted) . '</p></td>';
    $html .= '</tr></table>';

    if ($footer !== '') {
        $html .= '<img class="nl-footer" alt="Providing Best Study and Travel Abroad Services" src="' . $footer . '">';
    }
    $html .= '</div>';

    return $html;
}

function netherlands_work_contract_pdf(mysqli $conn, int $id): string
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $stmt = $conn->prepare('SELECT * FROM netherlands_work_contracts WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return '';
    }

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><style>@page { size: A4; margin: 12mm 14mm 14mm 14mm; } body { margin:0; padding:0; }'
        . netherlands_work_contract_css()
        . '</style></head><body>'
        . netherlands_work_contract_html($row, false)
        . '</body></html>';

    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', true);
    $options->set('isHtml5ParserEnabled', true);
    $options->set('defaultFont', 'Times New Roman');
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    $dir = dirname(__DIR__) . '/uploads/contracts';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $prefix = netherlands_work_contract_variant($row) === 'sponsored' ? 'sponsored_netherlands_work_' : 'netherlands_work_';
    $relative = 'uploads/contracts/' . $prefix . $id . '.pdf';
    file_put_contents(dirname(__DIR__) . '/' . $relative, $dompdf->output());

    $upd = $conn->prepare('UPDATE netherlands_work_contracts SET pdf_path = ? WHERE id = ?');
    if ($upd) {
        $upd->bind_param('si', $relative, $id);
        $upd->execute();
        $upd->close();
    }

    return $relative;
}
