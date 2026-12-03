<?php
declare(strict_types=1);

function qatar_work_contract_ensure_schema(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS qatar_work_contracts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            contract_token CHAR(32) NOT NULL,
            reference_number VARCHAR(40) DEFAULT NULL,
            language VARCHAR(16) NOT NULL DEFAULT 'english',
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

    $cols = [];
    $res = $conn->query('SHOW COLUMNS FROM `qatar_work_contracts`');
    if ($res) {
        while ($col = $res->fetch_assoc()) {
            $cols[strtolower((string) ($col['Field'] ?? ''))] = true;
        }
        $res->free();
    }
    if (!isset($cols['language'])) {
        $conn->query("ALTER TABLE `qatar_work_contracts` ADD COLUMN `language` VARCHAR(16) NOT NULL DEFAULT 'english' AFTER `reference_number`");
    }
}

function qatar_work_contract_lang(array $row): string
{
    $lang = strtolower(trim((string) ($row['language'] ?? 'english')));

    return $lang === 'french' ? 'french' : 'english';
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
function qatar_work_contract_format_date(string $value, string $lang): string
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        return $value;
    }
    $day = DateTime::createFromFormat('Y-m-d', $value);
    if (!$day instanceof DateTime) {
        return $value;
    }
    if ($lang === 'french') {
        $months = [
            1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin',
            7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre',
        ];

        return (int) $day->format('j') . ' ' . $months[(int) $day->format('n')] . ' ' . $day->format('Y');
    }

    return $day->format('j F Y');
}

function qatar_work_contract_field(string $key, array $row, bool $live, string $placeholder, string $type = 'text'): string
{
    $value = trim((string) ($row[$key] ?? ''));
    if ($key === 'agreement_date' && $value === '') {
        $value = qatar_work_contract_today();
    }
    if (!$live) {
        if ($key === 'agreement_date') {
            $value = qatar_work_contract_format_date($value, qatar_work_contract_lang($row));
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
    $lang = qatar_work_contract_lang($row);
    $fr = $lang === 'french';
    $root = dirname(__DIR__);
    $letterhead = qatar_work_contract_image($root . '/assets/qatar-contract/letterhead.png');
    $footer = qatar_work_contract_image($root . '/assets/qatar-contract/letter-footer.png');
    $sig = qatar_work_contract_image($root . '/admin/signature-manager.png');
    $stamp = qatar_work_contract_image($root . '/admin/employer-signature.png');

    $companySign = '';
    if ($sig !== '') {
        $companySign .= '<img class="qt-sig" alt="' . ($fr ? 'Signature de l’entreprise' : 'Company signature') . '" src="' . $sig . '">';
    }
    if ($stamp !== '') {
        $companySign .= '<img class="qt-stamp" alt="' . ($fr ? 'Cachet de l’entreprise' : 'Company stamp') . '" src="' . $stamp . '">';
    }

    $clientSign = '';
    $drawn = (string) ($row['signature_image'] ?? '');
    if (str_starts_with($drawn, 'data:image/png;base64,')) {
        $clientSign = '<img class="qt-sig" alt="' . ($fr ? 'Signature du client' : 'Client signature') . '" src="' . qatar_work_contract_h($drawn) . '">';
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

    $t = $fr ? [
        'title' => 'Travail au Qatar – Accord de service',
        'ref' => 'Référence',
        'intro' => 'Le présent accord est conclu entre <strong>PARROT CANADA VISA CONSULTANT CO. LTD.</strong> (l’Entreprise) et le candidat soussigné (le Client).',
        's1' => '1. Informations du client',
        'full_name' => 'Nom complet',
        'passport' => 'Numéro de passeport',
        'nationality' => 'Nationalité',
        'phone' => 'Téléphone',
        'email' => 'Courriel',
        'date' => 'Date de l’accord',
        's2' => '2. Portée des services',
        'scope' => 'Assistance à la demande d’emploi et au placement, soutien documentaire pour le visa de travail, billet d’avion vers le Qatar et orientation avant le départ.',
        's3' => '3. Forfait et calendrier de paiement',
        'milestone' => 'Étape',
        'amount' => 'Montant',
        'm1' => 'Paiement initial – avant le début du processus',
        'm2' => 'Après l’approbation officielle du visa de travail',
        'm3' => 'Forfait total (billet d’avion inclus)',
        's4' => '4. Politique de remboursement',
        'refund' => 'Le paiement initial de 1 000 USD est entièrement remboursable sans déduction si le visa de travail n’est pas approuvé. Les 2 000 USD restants ne sont exigibles qu’après l’approbation officielle du visa de travail.',
        's5' => '5. Responsabilités et conditions juridiques',
        'legal' => 'Le Client fournit des documents authentiques et exacts et collabore tout au long du processus. Les décisions de visa appartiennent aux autorités compétentes. Aucun frais de recrutement interdit ne peut être perçu ; tous les paiements sont soumis aux lois applicables en matière de recrutement, d’emploi et d’immigration.',
        's6' => '6. Signatures',
        'ack' => 'Les deux parties reconnaissent et acceptent les termes du présent accord.',
        'company' => 'Pour l’Entreprise',
        'owner' => 'Propriétaire et directeur général',
        'client' => 'Client',
        'date_label' => 'Date',
        'date_live' => 'La date saisie ci-dessus',
        'name_live' => 'Le nom saisi ci-dessus',
    ] : [
        'title' => 'Work in Qatar – Service Agreement',
        'ref' => 'Reference',
        'intro' => 'This agreement is between <strong>PARROT CANADA VISA CONSULTANT CO. LTD.</strong> (the Company) and the undersigned applicant (the Client).',
        's1' => '1. Client information',
        'full_name' => 'Full name',
        'passport' => 'Passport number',
        'nationality' => 'Nationality',
        'phone' => 'Telephone',
        'email' => 'Email',
        'date' => 'Agreement date',
        's2' => '2. Scope of services',
        'scope' => 'Employment application and placement assistance, work visa documentation support, flight ticket to Qatar and pre-departure guidance.',
        's3' => '3. Package and payment schedule',
        'milestone' => 'Milestone',
        'amount' => 'Amount',
        'm1' => 'Initial payment – before starting the process',
        'm2' => 'After official work visa approval',
        'm3' => 'Total package (including flight ticket)',
        's4' => '4. Refund policy',
        'refund' => 'The initial $1,000 USD is fully refundable without deductions if the work visa is not approved. The remaining $2,000 USD is payable only after official work visa approval.',
        's5' => '5. Responsibilities and legal conditions',
        'legal' => 'The Client shall provide genuine and accurate documents and cooperate throughout the process. Visa decisions rest with the competent authorities. No prohibited recruitment fees may be collected; all payments are subject to applicable recruitment, employment and immigration laws.',
        's6' => '6. Signatures',
        'ack' => 'Both parties acknowledge and accept the terms of this agreement.',
        'company' => 'For the Company',
        'owner' => 'Owner &amp; Managing Director',
        'client' => 'Client',
        'date_label' => 'Date',
        'date_live' => 'The date entered above',
        'name_live' => 'The name entered above',
    ];

    $html = '<article class="qt">';
    if ($letterhead !== '') {
        $html .= '<img class="qt-letterhead" alt="Parrot Canada Visa Consultant Company" src="' . $letterhead . '">';
    }
    $html .= '<h1 class="qt-title">' . $t['title'] . '</h1>';
    $html .= '<p class="qt-meta">' . $t['ref'] . ' : ' . qatar_work_contract_h($ref !== '' ? $ref : '—') . '</p>';
    $html .= '<p class="qt-intro">' . $t['intro'] . '</p>';

    $html .= '<h2>' . $t['s1'] . '</h2>';
    $html .= '<div class="qt-box">';
    $html .= '<span class="qt-label">' . $t['full_name'] . '</span>' . $f('client_name', $t['full_name']);
    $html .= '<table class="qt-grid"><tr><td><span class="qt-label">' . $t['passport'] . '</span>' . $f('passport_number', $t['passport']) . '</td>';
    $html .= '<td><span class="qt-label">' . $t['nationality'] . '</span>' . $f('nationality', $t['nationality']) . '</td></tr></table>';
    $html .= '<table class="qt-grid"><tr><td><span class="qt-label">' . $t['phone'] . '</span>' . $f('phone', $t['phone']) . '</td>';
    $html .= '<td><span class="qt-label">' . $t['email'] . '</span>' . $f('email', $t['email'], 'email') . '</td></tr></table>';
    $html .= '<span class="qt-label">' . $t['date'] . '</span>' . $f('agreement_date', $t['date'], 'date');
    $html .= '</div>';

    $html .= '<h2>' . $t['s2'] . '</h2>';
    $html .= '<p>' . $t['scope'] . '</p>';

    $html .= '<h2>' . $t['s3'] . '</h2>';
    $html .= '<table class="qt-pack"><thead><tr><th>' . $t['milestone'] . '</th><th>' . $t['amount'] . '</th></tr></thead><tbody>';
    $html .= '<tr><td>' . $t['m1'] . '</td><td><strong>USD 1,000</strong></td></tr>';
    $html .= '<tr><td>' . $t['m2'] . '</td><td><strong>USD 2,000</strong></td></tr>';
    $html .= '<tr><td>' . $t['m3'] . '</td><td><strong>USD 3,000</strong></td></tr>';
    $html .= '</tbody></table>';

    $html .= '<h2>' . $t['s4'] . '</h2>';
    $html .= '<p>' . $t['refund'] . '</p>';

    $html .= '<h2>' . $t['s5'] . '</h2>';
    $html .= '<p>' . $t['legal'] . '</p>';

    $html .= '<h2>' . $t['s6'] . '</h2>';
    $html .= '<p>' . $t['ack'] . '</p>';
    if ($live) {
        $dateLine = '<span class="qt-value">' . $t['date_live'] . '</span>';
        $clientLine = '<span class="qt-value">' . $t['name_live'] . '</span>';
    } else {
        $dateLine = qatar_work_contract_field('agreement_date', $row, false, $t['date'], 'date');
        $clientLine = qatar_work_contract_field('client_name', $row, false, $t['full_name']);
    }
    $html .= '<table class="qt-sign"><tr>';
    $html .= '<td><h3>' . $t['company'] . '</h3><p><strong>Dr. Jean Pierre Twajamahoro</strong><br>' . $t['owner'] . '</p>' . $companySign . '<p><span class="qt-label">' . $t['date_label'] . '</span> ' . $dateLine . '</p></td>';
    $html .= '<td><h3>' . $t['client'] . '</h3><p>' . $clientLine . '</p>' . $clientSign . '<p><span class="qt-label">' . $t['date_label'] . '</span> ' . $dateLine . '</p></td>';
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
