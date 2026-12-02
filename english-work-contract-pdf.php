<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/professional-pdf-generator.php';
require_once __DIR__ . '/helpers/b2b_work_agreement.php';

/**
 * Signed PDF layout matching Parrot Work Visa B2B Updated.docx
 * Header on first page only; footer on last page only.
 */
class EnglishWorkContractPDF extends ProfessionalPDFGenerator
{
    private const GREEN = '#2f5d28';

    protected function fetchContract(int $contractId): ?array
    {
        $stmt = $this->conn->prepare("
            SELECT
                wc.id,
                wc.contract_token,
                wc.language,
                wc.status,
                wc.company_name,
                wc.registration_number,
                wc.company_email,
                wc.company_phone,
                wc.company_address,
                wc.representative_name,
                wc.representative_title,
                wc.representative_email,
                wc.signed_date,
                COALESCE(NULLIF(wc.signature_image, ''), ws.signature_image) AS signature_image
            FROM work_contracts wc
            LEFT JOIN work_signatures ws ON wc.id = ws.contract_id
            WHERE wc.id = ? AND wc.status = 'signed'
            LIMIT 1
        ");
        $stmt->bind_param("i", $contractId);
        $stmt->execute();
        $contract = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $contract ?: null;
    }

    protected function createPDF(string $html): string
    {
        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'Times-Roman');
        $options->set('dpi', 150);
        $options->set('isRemoteEnabled', true);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('isFontSubsettingEnabled', true);
        $options->set('defaultPaperSize', 'a4');
        $options->set('defaultPaperOrientation', 'portrait');

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfDir = __DIR__ . '/contracts/work';
        if (!is_dir($pdfDir)) {
            mkdir($pdfDir, 0777, true);
        }

        $pdfPath = $pdfDir . '/' . $this->getFilename();
        file_put_contents($pdfPath, $dompdf->output());
        return $pdfPath;
    }

    protected function getFilename(): string
    {
        return 'work-contract-' . $this->contract['id'] . '-' . date('Y-m-d') . '.pdf';
    }

    protected function getContractTitle(): string
    {
        return 'STRATEGIC B2B PARTNERSHIP AGREEMENT';
    }

    protected function getSubtitle(): string
    {
        return 'International employment, work permits and Canadian permanent residence support<br>CANADA • EUROPE • GULF COOPERATION COUNCIL (GCC)';
    }

    private function assetDataUri(string $relativePath): string
    {
        $path = __DIR__ . '/' . ltrim($relativePath, '/');
        if (!is_file($path)) {
            return '';
        }
        return 'data:image/png;base64,' . base64_encode((string) file_get_contents($path));
    }

    protected function getLetterheadHtml(): string
    {
        $src = $this->assetDataUri('assets/work-contract/letterhead.png');
        if ($src === '') {
            return '';
        }
        return '<div class="letterhead-first"><img class="letterhead-img" src="' . $this->esc($src) . '" alt="Parrot Canada Visa Consultant Company"></div>';
    }

    protected function getLetterFooterHtml(): string
    {
        $src = $this->assetDataUri('assets/work-contract/letter-footer.png');
        if ($src === '') {
            return '';
        }
        return '<div class="letter-footer-last"><img class="letter-footer-img" src="' . $this->esc($src) . '" alt="Providing Best Study and Travel Abroad Services"></div>';
    }

    private function filled(string $value, string $fallback = '—'): string
    {
        $value = trim($value);
        return $value !== '' ? $value : $fallback;
    }

    protected function getProfessionalStyles(): string
    {
        $green = self::GREEN;
        return <<<CSS
@page {
    size: A4;
    margin: 14mm 16mm 14mm 16mm;
}
* { box-sizing: border-box; }
body {
    font-family: "Times New Roman", Times, serif;
    font-size: 11pt;
    line-height: 1.4;
    color: #111;
    margin: 0;
    padding: 0;
}
.document { width: 100%; }
.letterhead-first {
    margin: 0 0 10pt 0;
    page-break-after: avoid;
}
.letterhead-img {
    display: block;
    width: 100%;
    height: auto;
}
.letter-footer-last {
    margin: 18pt 0 0 0;
    page-break-before: avoid;
}
.letter-footer-img {
    display: block;
    width: 100%;
    height: auto;
}
.header {
    text-align: center;
    margin: 0 0 10pt 0;
    border: none;
    page-break-after: avoid;
}
h1 {
    text-align: center;
    color: {$green};
    font-size: 15pt;
    font-weight: bold;
    margin: 0 0 6pt 0;
    letter-spacing: 0.2px;
    text-transform: uppercase;
    line-height: 1.2;
}
.subtitle {
    text-align: center;
    color: #111;
    font-size: 10.5pt;
    font-weight: bold;
    font-style: normal;
    margin: 0 0 12pt 0;
    line-height: 1.35;
}
h2 {
    color: {$green};
    font-size: 12pt;
    font-weight: bold;
    margin: 12pt 0 6pt 0;
    border: none;
    padding: 0;
    page-break-after: avoid;
}
p {
    margin: 0 0 7pt 0;
    text-align: justify;
    font-size: 11pt;
    line-height: 1.4;
    color: #111;
}
strong { color: #111; font-weight: bold; }
.fee-table {
    width: 100%;
    border-collapse: collapse;
    margin: 6pt 0 10pt 0;
    page-break-inside: avoid;
}
.fee-table th,
.fee-table td {
    border: 1px solid #333;
    padding: 5pt 6pt;
    text-align: left;
    font-size: 10.5pt;
    vertical-align: top;
}
.fee-table th {
    background: #eef5ec;
    color: {$green};
    font-weight: bold;
}
.party-intro { margin-bottom: 8pt; }
.partner-id-box {
    margin: 8pt 0 12pt 0;
    border: 1.5pt solid {$green};
    background: #f3f8f1;
    padding: 8pt 10pt;
    page-break-inside: avoid;
}
.partner-id-title {
    color: {$green};
    font-size: 11.5pt;
    font-weight: bold;
    margin: 0 0 8pt 0;
}
.partner-id-table {
    width: 100%;
    border-collapse: collapse;
}
.partner-id-table td {
    vertical-align: top;
    padding: 4pt 0;
    font-size: 11pt;
    line-height: 1.35;
}
.partner-id-table .label {
    width: 42%;
    color: {$green};
    font-weight: bold;
    padding-right: 8pt;
}
.partner-id-table .value {
    width: 58%;
    color: #111;
    font-weight: bold;
    border-bottom: 1px solid #2f5d28;
    padding-bottom: 2pt;
}
.sig-wrap {
    margin-top: 16pt;
    page-break-inside: avoid;
}
.sig-table {
    width: 100%;
    border-collapse: collapse;
    page-break-inside: avoid;
}
.sig-table td {
    width: 50%;
    vertical-align: top;
    padding: 6pt 10pt 0 0;
    font-size: 11pt;
    line-height: 1.4;
}
.sig-table td + td {
    padding-left: 12pt;
    border-left: 1px solid #c9dbc4;
}
.sig-title {
    color: {$green};
    font-weight: bold;
    margin: 0 0 8pt 0;
    text-transform: uppercase;
}
.sig-line { margin: 0 0 7pt 0; }
.sig-manager-img {
    max-height: 48pt;
    max-width: 200pt;
    display: block;
    margin: 2pt 0 6pt 0;
}
.sig-stamp-img {
    max-height: 90pt;
    max-width: 180pt;
    display: block;
    margin: 2pt 0 6pt 0;
}
.partner-sig-img {
    max-height: 64pt;
    max-width: 100%;
    display: block;
    margin: 2pt 0 6pt 0;
}
.partner-sig-box {
    border: 1px dashed #9ca3af;
    min-height: 56pt;
    padding: 4pt;
    margin: 2pt 0 6pt 0;
    background: #fff;
}
CSS;
    }

    protected function getPartiesSection(): string
    {
        $partnerName = $this->esc($this->filled((string) ($this->contract['company_name'] ?? '')));
        $registration = $this->esc($this->filled((string) ($this->contract['registration_number'] ?? '')));
        $repName = $this->esc($this->filled((string) ($this->contract['representative_name'] ?? '')));
        $repTitle = $this->esc($this->filled((string) ($this->contract['representative_title'] ?? '')));
        $email = $this->esc($this->filled((string) (($this->contract['company_email'] ?: $this->contract['representative_email']) ?? '')));
        $phone = $this->esc($this->filled((string) ($this->contract['company_phone'] ?? ''), ''));
        $address = $this->esc($this->filled((string) ($this->contract['company_address'] ?? '')));
        $emailPhone = trim($email . ($phone !== '' ? ' / ' . $phone : ''));
        if ($emailPhone === '') {
            $emailPhone = '—';
        }
        $repCombined = trim($repName . ($repTitle !== '—' && $repTitle !== '' ? ' / ' . $repTitle : ''));

        return <<<HTML
<h2>1. Parties</h2>
<div class="party-intro">
<p><strong>Parrot Canada Visa Consultant Co. Ltd.</strong> (“Parrot”), a private company limited by shares registered in Rwanda on 11 January 2024, company code/TIN 122190556, represented by Dr. Jean Pierre Twajamahoro, Owner &amp; Managing Director. Canadian business presence: Consultant Parrot Canada.</p>
<p>Registered address: Nduba, Gasabo, Kigali, Rwanda. Client service office: 141 KG 14 Avenue, Gisozi, near ULK Campus, Kigali. Canada business address: 282 Rue Vezina, App. 204, LaSalle, Quebec H8R 3M9. Email: infos@visaconsultantcanada.com | +1 (431) 302-0226.</p>
</div>
<div class="partner-id-box">
<p class="partner-id-title">Partner company (“Partner”) — identification</p>
<table class="partner-id-table">
<tr><td class="label">Partner company</td><td class="value">{$partnerName}</td></tr>
<tr><td class="label">Registration number / country</td><td class="value">{$registration}</td></tr>
<tr><td class="label">Authorized representative / title</td><td class="value">{$repCombined}</td></tr>
<tr><td class="label">Address</td><td class="value">{$address}</td></tr>
<tr><td class="label">Email / telephone</td><td class="value">{$emailPhone}</td></tr>
</table>
</div>
HTML;
    }

    protected function getSignatureSection(): string
    {
        $partnerName = $this->esc($this->filled((string) ($this->contract['company_name'] ?? '')));
        $repName = $this->esc($this->filled((string) ($this->contract['representative_name'] ?? '')));
        $repTitle = $this->esc($this->filled((string) ($this->contract['representative_title'] ?? '')));
        $signedDate = $this->formatSignedDate($this->contract['signed_date'] ?? '');
        $partnerSignature = $this->processSignatureImage($this->contract['signature_image'] ?? null, 'partner-sig-img');
        $managerSignature = $this->getManagerSignature();
        $companyStamp = $this->getCompanyStamp();

        return <<<HTML
<div class="sig-wrap">
<h2>16. Signatures</h2>
<p>By signing, both authorized representatives confirm that they have read, understood and accepted this agreement, including the 10% discount and worker protection provisions.</p>
<table class="sig-table">
<tr>
<td>
<p class="sig-title">FOR PARROT</p>
<p class="sig-line"><strong>Dr. Jean Pierre Twajamahoro</strong></p>
<p class="sig-line">Owner &amp; Managing Director</p>
<p class="sig-line"><strong>Signature:</strong></p>
{$managerSignature}
<p class="sig-line"><strong>Date:</strong> {$signedDate}</p>
<p class="sig-line"><strong>Company stamp:</strong></p>
{$companyStamp}
</td>
<td>
<p class="sig-title">FOR THE PARTNER</p>
<p class="sig-line"><strong>Name:</strong> {$repName}</p>
<p class="sig-line"><strong>Title:</strong> {$repTitle}</p>
<p class="sig-line"><strong>Company:</strong> {$partnerName}</p>
<p class="sig-line"><strong>Signature:</strong></p>
<div class="partner-sig-box">{$partnerSignature}</div>
<p class="sig-line"><strong>Date:</strong> {$signedDate}</p>
<p class="sig-line"><strong>Company stamp:</strong></p>
</td>
</tr>
</table>
</div>
HTML;
    }

    protected function getMainContent(): string
    {
        return pcvc_b2b_work_agreement_body('en', $this->contract, false);
    }

    protected function getFooterSection(): string
    {
        return $this->getLetterFooterHtml();
    }

    public function generate(): ?string
    {
        if (!$this->contract) {
            return null;
        }

        // Letterhead first (page 1 only via normal flow); footer last (after signatures).
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>'
            . $this->esc($this->getContractTitle())
            . '</title><style>'
            . $this->getProfessionalStyles()
            . '</style></head><body><div class="document">'
            . $this->getLetterheadHtml()
            . '<div class="header"><h1>'
            . $this->esc($this->getContractTitle())
            . '</h1><div class="subtitle">'
            . $this->getSubtitle()
            . '</div></div>'
            . $this->getPartiesSection()
            . $this->getMainContent()
            . $this->getSignatureSection()
            . $this->getFooterSection()
            . '</div></body></html>';

        return $this->createPDF($html);
    }
}

function generateProfessionalEnglishWorkPDF(int $contractId): ?string
{
    global $conn;
    $generator = new EnglishWorkContractPDF($conn, $contractId);
    return $generator->generate();
}
