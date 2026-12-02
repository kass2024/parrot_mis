<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/professional-pdf-generator.php';
require_once __DIR__ . '/helpers/b2b_work_agreement.php';

class EnglishWorkContractPDF extends ProfessionalPDFGenerator
{
    protected function fetchContract(int $contractId): ?array
    {
        $stmt = $this->conn->prepare("
            SELECT
                wc.id,
                wc.contract_token,
                wc.language,
                wc.status,
                wc.company_name,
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
        $options->set('dpi', 300);
        $options->set('isRemoteEnabled', true);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('isFontSubsettingEnabled', true);
        $options->set('defaultPaperSize', 'a4');
        $options->set('defaultPaperOrientation', 'portrait');
        $options->set('debugKeepTemp', false);
        $options->set('debugCss', false);
        $options->set('debugLayout', false);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfDir = __DIR__ . '/contracts/work';
        if (!is_dir($pdfDir)) {
            mkdir($pdfDir, 0777, true);
        }

        $filename = $this->getFilename();
        $pdfPath = $pdfDir . '/' . $filename;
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

    protected function getLetterheadHtml(): string
    {
        return $this->getImageAsset('assets/work-contract/letterhead.png', 'Parrot Canada Visa Consultant Company', 'letterhead-img');
    }

    protected function getLetterFooterHtml(): string
    {
        return $this->getImageAsset('assets/work-contract/letter-footer.png', 'Providing Best Study and Travel Abroad Services', 'letter-footer-img');
    }

    protected function getProfessionalStyles(): string
    {
        $styles = parent::getProfessionalStyles();
        $extra = '
        body { font-family: "Times New Roman", "Times", serif; font-size: 11.5pt; color: #111111; }
        .letterhead-img { display:block; width:100%; max-height:82pt; height:auto; margin:0 0 10pt 0; }
        .letter-footer-img { display:block; width:100%; max-height:28pt; height:auto; margin:16pt 0 0 0; }
        .header { border-bottom: none; margin-bottom: 4pt; padding-bottom: 0; text-align:center; }
        h1 { color:#2f5d28 !important; font-size:18pt; letter-spacing:0.4px; margin:4pt 0 6pt 0; line-height:1.15; }
        .subtitle { color:#111111 !important; font-style:normal; font-weight:700; font-size:11pt; margin-bottom:10pt; line-height:1.35; }
        h2 { color:#2f5d28 !important; border-bottom:none !important; font-size:13pt; margin-top:12pt; margin-bottom:6pt; }
        h3 { color:#2f5d28 !important; font-size:12pt; }
        strong { color:#2f5d28 !important; }
        .party-info { border:1px solid #c9dbc4; background:#f5f9f3; }
        .party-info h4 { color:#2f5d28; border-bottom-color:#c9dbc4; }
        .signature-section { border-top:2px solid #c9dbc4; }
        .sig-party-title, .company-title, .signature-label { color:#2f5d28 !important; border-bottom-color:#2f5d28 !important; }
        table th { background:#eef5ec !important; color:#2f5d28 !important; }
        ';
        return $styles . $extra;
    }

    protected function getPartiesSection(): string
    {
        $html = parent::getPartiesSection();
        return str_replace('<h2>1. PARTIES</h2>', '<h2>1. Parties</h2>', $html);
    }

    protected function getSignatureSection(): string
    {
        $html = parent::getSignatureSection();
        $html = str_replace('<h2>16. SIGNATURES</h2>', '<h2>16. Signatures</h2>', $html);
        return str_replace(
            'By signing below, the authorized representatives confirm that they have read, understood and accepted this agreement.',
            'By signing, both authorized representatives confirm that they have read, understood and accepted this agreement, including the 10% discount and worker protection provisions.',
            $html
        );
    }

    protected function getFooterSection(): string
    {
        return '<div class="letter-footer-wrap">' . $this->getLetterFooterHtml() . '</div>';
    }

    protected function getMainContent(): string
    {
        return pcvc_b2b_work_agreement_body('en', $this->contract, false);
    }

    public function generate(): ?string
    {
        if (!$this->contract) {
            return null;
        }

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
