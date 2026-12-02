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
        $options->set('defaultFont', 'Georgia');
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
        return 'Strategic B2B Partnership Agreement';
    }

    protected function getSubtitle(): string
    {
        return 'International employment, work permits and Canadian permanent residence support — CANADA • EUROPE • GULF COOPERATION COUNCIL (GCC)';
    }

    protected function getSignatureSection(): string
    {
        $html = parent::getSignatureSection();
        return str_replace(
            'By signing below, the authorized representatives confirm that they have read, understood and accepted this agreement.',
            'By signing, both authorized representatives confirm that they have read, understood and accepted this agreement, including the 10% discount and worker protection provisions.',
            $html
        );
    }

    protected function getMainContent(): string
    {
        return pcvc_b2b_work_agreement_body('en', $this->contract, false);
    }
}

function generateProfessionalEnglishWorkPDF(int $contractId): ?string
{
    global $conn;
    $generator = new EnglishWorkContractPDF($conn, $contractId);
    return $generator->generate();
}
