<?php
declare(strict_types=1);

/**
 * Poland Work Client Service Agreement (EUR 3,500 package).
 * Content aligned with POLAND_WORK_SERVICE_AGREEMENT_BLANK UPDATED.docx.
 */

function poland_work_contract_ensure_schema(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS poland_work_contracts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            contract_token CHAR(32) NOT NULL,
            reference_number VARCHAR(40) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            client_name VARCHAR(255) DEFAULT NULL,
            passport_number VARCHAR(80) DEFAULT NULL,
            nationality VARCHAR(120) DEFAULT NULL,
            date_of_birth DATE DEFAULT NULL,
            address VARCHAR(255) DEFAULT NULL,
            phone VARCHAR(80) DEFAULT NULL,
            email VARCHAR(255) DEFAULT NULL,
            application_ref VARCHAR(120) DEFAULT NULL,
            agreement_date DATE DEFAULT NULL,
            signature_image MEDIUMTEXT,
            pdf_path VARCHAR(255) DEFAULT NULL,
            sent_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            signed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_poland_work_token (contract_token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function poland_work_contract_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function poland_work_contract_image(string $path): string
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

function poland_work_contract_today(): string
{
    return (new DateTime('now', new DateTimeZone('Africa/Kigali')))->format('Y-m-d');
}

function poland_work_contract_format_date(string $value): string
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

function poland_work_contract_field(string $key, array $row, bool $live, string $placeholder, string $type = 'text'): string
{
    $value = trim((string) ($row[$key] ?? ''));
    if (($key === 'agreement_date' || $key === 'date_of_birth') && $value === '' && $key === 'agreement_date') {
        $value = poland_work_contract_today();
    }
    if (!$live) {
        if ($key === 'agreement_date' || $key === 'date_of_birth') {
            $value = $value !== '' ? poland_work_contract_format_date($value) : '';
        }

        return '<span class="pl-value">' . poland_work_contract_h($value !== '' ? $value : '—') . '</span>';
    }
    $inputType = $type === 'date' ? 'date' : ($type === 'email' ? 'email' : 'text');

    return '<input class="pl-field" id="' . poland_work_contract_h($key) . '" type="' . $inputType . '" value="' . poland_work_contract_h($value) . '" placeholder="' . poland_work_contract_h($placeholder) . '">';
}

function poland_work_contract_css(): string
{
    return <<<'CSS'
.pl { color:#111; font-family:"Times New Roman",Times,serif; font-size:11.5pt; line-height:1.45; }
.pl-letterhead { display:block; width:100%; height:auto; margin:0 0 12pt 0; }
.pl-footer { display:block; width:100%; height:auto; margin:18pt 0 0 0; }
.pl-company { text-align:center; color:#2f5d28; font-size:12pt; font-weight:700; margin:0 0 2pt; letter-spacing:.02em; }
.pl-title { text-align:center; color:#2f5d28; font-size:15pt; font-weight:700; margin:4pt 0 12pt; text-transform:uppercase; }
.pl-intro { margin:0 0 10pt; text-align:justify; }
.pl h2 { color:#2f5d28; font-size:12pt; margin:13pt 0 5pt; }
.pl p { margin:0 0 7pt; text-align:justify; }
.pl ul { margin:0 0 8pt 18pt; padding:0; }
.pl li { margin:0 0 4pt; text-align:justify; }
.pl-box { border:1.5pt solid #2f5d28; background:#f3f8f1; padding:10pt 12pt; margin:8pt 0 12pt; border-radius:4px; }
.pl-label { display:block; color:#2f5d28; font-weight:700; font-size:10.5pt; margin:6pt 0 2pt; }
.pl-grid { width:100%; border-collapse:collapse; }
.pl-grid td { width:50%; vertical-align:top; padding:2pt 8pt 2pt 0; }
.pl-pack { width:100%; border-collapse:collapse; margin:8pt 0; }
.pl-pack th, .pl-pack td { border:1px solid #333; padding:6pt 8pt; text-align:left; font-size:10.5pt; }
.pl-pack th { background:#eef5ec; color:#2f5d28; }
.pl-sign { width:100%; border-collapse:collapse; margin-top:12pt; page-break-inside:avoid; }
.pl-sign td { width:50%; vertical-align:top; padding:8pt 10pt 0 0; }
.pl-sign td + td { border-left:1px solid #c9dbc4; padding-left:12pt; }
.pl-sign h3 { color:#2f5d28; margin:0 0 8pt; font-size:11.5pt; text-transform:uppercase; }
img.pl-sig { height:56px; max-width:200px; display:block; margin:4pt 0 8pt; }
img.pl-stamp { height:90px; max-width:160px; display:block; margin:4pt 0 8pt; }
canvas.pl-pad { display:block; width:100%; height:110px; border:1px dashed #2f5d28; border-radius:6px; background:#fff; touch-action:none; }
input.pl-field { width:100%; box-sizing:border-box; margin-top:2px; border:1px solid #c9dbc4; border-radius:6px; background:#fff; padding:8px 10px; font:inherit; color:#111; border-bottom:2px solid #2f5d28; }
.pl-value { display:inline-block; min-width:120px; border-bottom:1px solid #2f5d28; font-weight:700; padding-bottom:1px; }
.pl-meta { color:#555; font-size:10pt; margin:0 0 8pt; text-align:center; }
.pl-note { font-size:10.5pt; color:#333; }
CSS;
}

/**
 * @param array<string, mixed> $row
 */
function poland_work_contract_html(array $row, bool $live): string
{
    $root = dirname(__DIR__);
    $letterhead = poland_work_contract_image($root . '/assets/qatar-contract/letterhead.png');
    $footer = poland_work_contract_image($root . '/assets/qatar-contract/letter-footer.png');
    $sig = poland_work_contract_image($root . '/admin/signature-manager.png');
    $stamp = poland_work_contract_image($root . '/admin/employer-signature.png');

    $companySign = '';
    if ($sig !== '') {
        $companySign .= '<img class="pl-sig" alt="Company signature" src="' . $sig . '">';
    }
    if ($stamp !== '') {
        $companySign .= '<img class="pl-stamp" alt="Company stamp" src="' . $stamp . '">';
    }

    $clientSign = '';
    $drawn = (string) ($row['signature_image'] ?? '');
    if (str_starts_with($drawn, 'data:image/png;base64,')) {
        $clientSign = '<img class="pl-sig" alt="Client signature" src="' . poland_work_contract_h($drawn) . '">';
    }
    if ($live) {
        $clientSign .= '<canvas class="pl-pad" id="clientPad"></canvas>';
    } elseif ($clientSign === '') {
        $clientSign = '<span class="pl-value">—</span>';
    }

    $ref = trim((string) ($row['reference_number'] ?? ''));
    $f = static function (string $key, string $placeholder, string $type = 'text') use ($row, $live): string {
        return poland_work_contract_field($key, $row, $live, $placeholder, $type);
    };

    $html = '<article class="pl">';
    if ($letterhead !== '') {
        $html .= '<img class="pl-letterhead" alt="Parrot Canada Visa Consultant Company" src="' . $letterhead . '">';
    }
    $html .= '<p class="pl-company">PARROT CANADA VISA CONSULTANT CO.LTD</p>';
    $html .= '<h1 class="pl-title">Poland Work Client Service Agreement</h1>';
    $html .= '<p class="pl-meta">Agreement Reference: ' . poland_work_contract_h($ref !== '' ? $ref : '—') . '</p>';

    $html .= '<p class="pl-intro">This Service Agreement ("Agreement") is entered into on the date indicated below between:</p>';
    $html .= '<p><strong>PARROT CANADA VISA CONSULTANT CO.LTD</strong><br>Represented by: <strong>Dr. Jean Pierre Twajamahoro</strong><br>(Hereinafter referred to as "the Company")</p>';
    $html .= '<p style="text-align:center;font-weight:700;margin:10pt 0">AND</p>';

    $html .= '<h2>CLIENT INFORMATION</h2>';
    $html .= '<div class="pl-box">';
    $html .= '<span class="pl-label">Full Name</span>' . $f('client_name', 'Full name');
    $html .= '<table class="pl-grid"><tr><td><span class="pl-label">Passport Number</span>' . $f('passport_number', 'Passport number') . '</td>';
    $html .= '<td><span class="pl-label">Nationality</span>' . $f('nationality', 'Nationality') . '</td></tr></table>';
    $html .= '<table class="pl-grid"><tr><td><span class="pl-label">Date of Birth</span>' . $f('date_of_birth', 'Date of birth', 'date') . '</td>';
    $html .= '<td><span class="pl-label">Telephone</span>' . $f('phone', 'Telephone') . '</td></tr></table>';
    $html .= '<span class="pl-label">Address</span>' . $f('address', 'Address');
    $html .= '<table class="pl-grid"><tr><td><span class="pl-label">Email</span>' . $f('email', 'Email', 'email') . '</td>';
    $html .= '<td><span class="pl-label">Application Ref</span>' . $f('application_ref', 'Application reference') . '</td></tr></table>';
    $html .= '<span class="pl-label">Agreement Date</span>' . $f('agreement_date', 'Agreement date', 'date');
    $html .= '</div>';
    $html .= '<p class="pl-note">(Hereinafter referred to as "the Client")</p>';
    $html .= '<p>The Company and the Client shall collectively be referred to as "the Parties."</p>';

    $html .= '<h2>1. PURPOSE</h2>';
    $html .= '<p>This Agreement records the scope and payment schedule for services relating to the Client\'s proposed employment process in Poland. It also explains the work-permit coordination process that may begin after the Client successfully passes the pre-assessment. A final employment offer, work permit, visa, travel authorization and entry into Poland remain subject to the decisions of the employer and the competent authorities.</p>';

    $html .= '<h2>2. SCOPE OF SERVICES</h2>';
    $html .= '<p>Subject to the Client\'s eligibility, genuine documents and separate written instructions, services may include eligibility screening, CV review, profile organization, administrative document review, interview preparation, communication with an employer or recruitment partner, work-permit process coordination, visa-application document organization and general follow-up. Any legal or regulated professional service, where required, will be provided only by an appropriately authorized professional.</p>';

    $html .= '<h2>2.1. WORK-PERMIT PROCESS AFTER SUCCESSFUL PRE-ASSESSMENT</h2>';
    $html .= '<p>Once the Client successfully passes the pre-assessment, PARROT CANADA VISA CONSULTANT CO.LTD may refer the Client\'s profile to its employer, recruitment partner or other approved third party for consideration and coordination of the proposed Poland employment process.</p>';
    $html .= '<p>The relevant employer or partner may review the Client\'s profile, request an interview or additional documents, and decide whether to continue with employment and work-permit processing. The Client must remain eligible, respond promptly, provide genuine documents and satisfy all employer and authority requirements.</p>';
    $html .= '<p>PARROT CANADA VISA CONSULTANT CO.LTD will use reasonable efforts to coordinate the agreed process. However, the employer and competent Polish authorities independently make the final decisions. The Company cannot guarantee a job offer, work permit, visa, processing time, travel date or entry into Poland.</p>';

    $html .= '<h2>3. RESPONSIBILITIES</h2>';
    $html .= '<p><strong>Client:</strong> Provide genuine documents and accurate information, disclose previous refusals and relevant immigration history, attend interviews and appointments, satisfy language and employment requirements, review all documents before submission, make payments only against official requests, and promptly notify the Company of any material change.</p>';
    $html .= '<p><strong>Company:</strong> Act professionally, protect personal information, communicate material updates, conduct or coordinate the pre-assessment, organize agreed client-side documents, coordinate with the employer or partner, issue an official receipt for every payment, and identify which services can lawfully be provided and charged to the Client.</p>';

    $html .= '<h2>4. PROPOSED FEES AND PAYMENT MILESTONES</h2>';
    $html .= '<p>The Parties agree to a total package of <strong>EUR 3,500</strong>, payable according to the following milestones, subject to confirmation that each charge is lawful, itemized and relates solely to client-payable services.</p>';
    $html .= '<table class="pl-pack"><thead><tr><th>Payment</th><th>Trigger</th><th>Amount</th></tr></thead><tbody>';
    $html .= '<tr><td>First installment</td><td>Paid before the agreed process and services begin</td><td><strong>EUR 1,000</strong></td></tr>';
    $html .= '<tr><td>Second installment</td><td>Paid once authentic work-permit documentation is issued and available for verification</td><td><strong>EUR 1,500</strong></td></tr>';
    $html .= '<tr><td>Third installment</td><td>Paid once the Polish visa is approved</td><td><strong>EUR 1,000</strong></td></tr>';
    $html .= '<tr><td colspan="2"><strong>TOTAL</strong></td><td><strong>EUR 3,500</strong></td></tr>';
    $html .= '</tbody></table>';
    $html .= '<p class="pl-note"><strong>Compliance condition:</strong> The stated amounts are for lawful client-side services and coordination. No amount is a payment for purchasing a job offer or work permit, and no employer-side cost that applicable law requires the employer or recruiter to bear may be transferred to the Client.</p>';

    $html .= '<h2>5. THIRD-PARTY EXPENSES</h2>';
    $html .= '<p>Government and consular fees, biometrics, medical examinations, police certificates, translations, legalization, notarization, courier charges, insurance, flights, accommodation, transportation and personal living expenses are separate unless specifically included in a signed written schedule. The Client must receive advance written notice before any additional charge is requested.</p>';

    $html .= '<h2>6. REFUNDS AND CANCELLATION</h2>';
    $html .= '<p>The Company will provide the Client with a written description of each chargeable service, the work completed and the applicable refund conditions before accepting payment.</p>';
    $html .= '<p>Each installment is linked to a separate milestone. An installment is not due before its milestone is reached. Amounts paid for services already completed are non-refundable to the extent permitted by law. Any unearned service amount will be refunded after deduction of documented, lawful and non-refundable third-party expenses.</p>';
    $html .= '<p>If no work-permit documentation is issued, the second and third installments are not due. If work-permit documentation is issued but the visa is refused, the third installment is not due. The second installment relates to the completed work-permit milestone and is not automatically refundable.</p>';
    $html .= '<p>If a refusal or process failure results directly and solely from a documented error, omission, negligence or failure by PARROT CANADA VISA CONSULTANT CO.LTD or its partner, any refund due will be calculated in writing according to applicable law, excluding:</p>';
    $html .= '<ul><li>Government, consular and biometric fees;</li><li>Medical-examination and police-certificate fees;</li><li>Translation, legalization, notarization, courier and insurance costs;</li><li>Administrative fees for services already completed; and</li><li>Other non-refundable third-party expenses already incurred for the Client.</li></ul>';
    $html .= '<p>No refund will be provided when refusal, cancellation, delay or loss results wholly or partly from:</p>';
    $html .= '<ul><li>False, misleading, incomplete, inconsistent or fraudulent information or documents;</li><li>Failure to disclose previous visa refusals, immigration history, criminal matters or relevant medical issues;</li><li>Medical or criminal inadmissibility, security concerns or previous immigration violations;</li><li>Failure to meet employer, qualification, language, experience or financial requirements;</li><li>Failure to provide documents, attend appointments, participate in interviews or respond on time;</li><li>Withdrawal, cancellation or abandonment of the process by the Client; or</li><li>Any employer, partner or authority decision outside the reasonable control of the Company.</li></ul>';
    $html .= '<p>Either party may terminate this Agreement by written notice, subject to applicable law, services already completed and non-refundable third-party costs already incurred. Any refund due will be explained to the Client in writing.</p>';

    $html .= '<h2>7. CONFIDENTIALITY AND CONSENT</h2>';
    $html .= '<p>Personal information may be used for the agreed services and disclosed to prospective employers, recruitment partners, document-service providers, authorized professionals or competent authorities only with valid consent or where required by law. The Client may withdraw consent in writing, understanding that withdrawal may prevent the process from continuing.</p>';

    $html .= '<h2>8. WORK-PERMIT COORDINATION AND NO VISA GUARANTEE</h2>';
    $html .= '<p>After a successful pre-assessment and subject to employer acceptance, the Company will coordinate the agreed administrative process with the relevant employer or partner. The work-permit application and employment decision belong to the employer and competent Polish authorities. The visa decision belongs to the competent Polish consular authority. Processing times, approval, travel and entry are not guaranteed.</p>';
    $html .= '<p>The Client must independently review the employer\'s identity, job title, salary, location, working hours, accommodation arrangements and employment contract before accepting employment or travelling. Applicable recruitment, consumer-protection, employment, immigration and data-protection laws prevail over any conflicting term.</p>';

    $html .= '<h2>9. CLIENT ACKNOWLEDGMENT</h2>';
    $html .= '<p>By signing, the Client confirms that the Client understands: (a) this is a service agreement and not an employment contract; (b) the total package is EUR 3,500; (c) the installments become payable only at the milestones stated in section 4; (d) the employer and authorities independently make the final decisions; and (e) no promise of a work permit, visa, travel date or entry into Poland has been made.</p>';

    $html .= '<h2>10. GOVERNING LAW AND DISPUTE RESOLUTION</h2>';
    $html .= '<p>The Parties will first attempt to resolve any dispute through written notice and good-faith discussion. This Agreement is governed by the laws of <strong>Rwanda</strong> and all mandatory applicable laws of Poland. Any unresolved dispute may be submitted to a lawful forum agreed by the Parties or having jurisdiction.</p>';

    $html .= '<h2>11. ENTIRE AGREEMENT</h2>';
    $html .= '<p>This Agreement, together with any signed schedule, invoice and receipt, records the entire agreement for the services described. Any change must be written and signed by both Parties. If one provision is invalid or unenforceable, the remaining provisions continue to apply to the extent permitted by law.</p>';

    if ($live) {
        $dateLine = '<span class="pl-value">The date entered above</span>';
        $clientLine = '<span class="pl-value">The name entered above</span>';
        $passportLine = '<span class="pl-value">The passport entered above</span>';
    } else {
        $dateLine = poland_work_contract_field('agreement_date', $row, false, 'Agreement date', 'date');
        $clientLine = poland_work_contract_field('client_name', $row, false, 'Full name');
        $passportLine = poland_work_contract_field('passport_number', $row, false, 'Passport number');
    }

    $html .= '<table class="pl-sign"><tr>';
    $html .= '<td><h3>Signed for Parrot Canada Visa Consultant Co.Ltd</h3>';
    $html .= '<p><strong>Dr. Jean Pierre Twajamahoro</strong><br>Owner &amp; Managing Director</p>' . $companySign;
    $html .= '<p><span class="pl-label">Date</span> ' . $dateLine . '</p></td>';
    $html .= '<td><h3>Signed by the Client</h3>';
    $html .= '<p>' . $clientLine . '<br>Passport: ' . $passportLine . '</p>' . $clientSign;
    $html .= '<p><span class="pl-label">Date</span> ' . $dateLine . '</p></td>';
    $html .= '</tr></table>';

    if ($footer !== '') {
        $html .= '<img class="pl-footer" alt="Providing Best Study and Travel Abroad Services" src="' . $footer . '">';
    }
    $html .= '</article>';

    return $html;
}

function poland_work_contract_pdf(mysqli $conn, int $id): string
{
    $stmt = $conn->prepare('SELECT * FROM poland_work_contracts WHERE id = ? LIMIT 1');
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
    $html = '<html><head><meta charset="UTF-8"><style>body{margin:0;}@page{margin:12mm;}' . poland_work_contract_css() . '</style></head><body>'
        . poland_work_contract_html($row, false) . '</body></html>';
    $dir = dirname(__DIR__) . '/uploads/poland-work-contracts';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $relative = 'uploads/poland-work-contracts/poland-' . $id . '.pdf';
    $dompdf = new Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'Times-Roman']);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4');
    $dompdf->render();
    file_put_contents(dirname(__DIR__) . '/' . $relative, $dompdf->output());
    $save = $conn->prepare('UPDATE poland_work_contracts SET pdf_path = ? WHERE id = ?');
    if ($save) {
        $save->bind_param('si', $relative, $id);
        $save->execute();
        $save->close();
    }

    return $relative;
}
