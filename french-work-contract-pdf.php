<?php
declare(strict_types=1);

require_once __DIR__ . '/english-work-contract-pdf.php';

class FrenchWorkContractPDF extends EnglishWorkContractPDF
{
    protected function getFilename(): string
    {
        return 'contrat-travail-b2b-' . $this->contract['id'] . '-' . date('Y-m-d') . '.pdf';
    }

    protected function getContractTitle(): string
    {
        return 'ACCORD DE PARTENARIAT STRATÉGIQUE B2B';
    }

    protected function getSubtitle(): string
    {
        return 'Emploi international, permis de travail et soutien à la résidence permanente canadienne<br>CANADA • EUROPE • CONSEIL DE COOPÉRATION DU GOLFE (CCG)';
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
<p><strong>Parrot Canada Visa Consultant Co. Ltd.</strong> (« Parrot »), société privée à responsabilité limitée enregistrée au Rwanda le 11 janvier 2024, code/TIN 122190556, représentée par le Dr Jean Pierre Twajamahoro, propriétaire et directeur général. Présence canadienne : Consultant Parrot Canada.</p>
<p>Adresse enregistrée : Nduba, Gasabo, Kigali, Rwanda. Bureau de service client : 141 KG 14 Avenue, Gisozi, près du campus ULK, Kigali. Adresse d’affaires au Canada : 282 Rue Vezina, App. 204, LaSalle, Quebec H8R 3M9. Courriel : infos@visaconsultantcanada.com | +1 (431) 302-0226.</p>
</div>
<div class="partner-id-box">
<p class="partner-id-title">Entreprise partenaire (« Partenaire ») — identification</p>
<table class="partner-id-table">
<tr><td class="label">Entreprise partenaire</td><td class="value">{$partnerName}</td></tr>
<tr><td class="label">Numéro d’enregistrement / pays</td><td class="value">{$registration}</td></tr>
<tr><td class="label">Représentant autorisé / fonction</td><td class="value">{$repCombined}</td></tr>
<tr><td class="label">Adresse</td><td class="value">{$address}</td></tr>
<tr><td class="label">Courriel / téléphone</td><td class="value">{$emailPhone}</td></tr>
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
<p>En signant, les deux représentants autorisés confirment avoir lu, compris et accepté le présent accord, y compris la remise de 10 % et les dispositions de protection des travailleurs.</p>
<table class="sig-table">
<tr>
<td>
<p class="sig-title">POUR PARROT</p>
<p class="sig-line"><strong>Dr Jean Pierre Twajamahoro</strong></p>
<p class="sig-line">Propriétaire et directeur général</p>
<p class="sig-line"><strong>Signature :</strong></p>
{$managerSignature}
<p class="sig-line"><strong>Date :</strong> {$signedDate}</p>
<p class="sig-line"><strong>Cachet de l’entreprise :</strong></p>
{$companyStamp}
</td>
<td>
<p class="sig-title">POUR LE PARTENAIRE</p>
<p class="sig-line"><strong>Nom :</strong> {$repName}</p>
<p class="sig-line"><strong>Fonction :</strong> {$repTitle}</p>
<p class="sig-line"><strong>Entreprise :</strong> {$partnerName}</p>
<p class="sig-line"><strong>Signature :</strong></p>
<div class="partner-sig-box">{$partnerSignature}</div>
<p class="sig-line"><strong>Date :</strong> {$signedDate}</p>
<p class="sig-line"><strong>Cachet de l’entreprise :</strong></p>
</td>
</tr>
</table>
</div>
HTML;
    }

    protected function getMainContent(): string
    {
        return pcvc_b2b_work_agreement_body('fr', $this->contract, false);
    }

    public function generate(): ?string
    {
        if (!$this->contract) {
            return null;
        }

        $html = '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><title>'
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

function generateProfessionalFrenchWorkPDF(int $contractId): ?string
{
    global $conn;
    $generator = new FrenchWorkContractPDF($conn, $contractId);
    return $generator->generate();
}
