<?php
declare(strict_types=1);

/**
 * CAD 500 licensed immigration consultant / lawyer fee for Canadian visa packages.
 */

const PCVC_CANADA_CONSULTANT_FEE_AMOUNT = 500.0;
const PCVC_CANADA_CONSULTANT_FEE_NAME = 'Licensed Immigration Consultant or Lawyer Fees';
const PCVC_CANADA_CONSULTANT_FEE_NAME_FR = 'Frais de consultant en immigration agréé ou d’avocat';

/**
 * Package codes that are Canada visa / study-permit based.
 *
 * @return list<string>
 */
function pcvc_canada_visa_package_codes(): array
{
    return [
        'p74',
        'p75',
        'p76',
        'p77loa',
        'p77loalawyer',
        'p714',
        'p719',
        'p720',
        'p710',
        'p710b',
        'p710promo',
    ];
}

function pcvc_is_canada_visa_package(string $code): bool
{
    return in_array($code, pcvc_canada_visa_package_codes(), true);
}

/**
 * Highlighted Important Notice for web contracts.
 */
function pcvc_canada_visa_consultant_notice_html(string $lang = 'en'): string
{
    $lang = strtolower(trim($lang)) === 'fr' ? 'fr' : 'en';

    if ($lang === 'fr') {
        $title = 'Avis important – En vigueur à compter de janvier 2025';
        $body = 'Dans le cadre de nos efforts continus visant à améliorer notre taux d’approbation des visas, les demandes de visa seront examinées et soumises professionnellement par des consultants en immigration canadiens agréés ou des avocats sous leurs titres de représentants autorisés.';
        $fee = 'Pour tous les visas canadiens<br><strong>Frais de consultant en immigration agréé ou d’avocat : <span class="fee-price">CAD 500</span></strong>';
    } else {
        $title = 'Important Notice – Effective January 2025';
        $body = 'As part of our ongoing efforts to improve our visa approval rate, visa applications will be professionally reviewed and submitted by licensed Canadian immigration consultants or lawyers under their authorized representative credentials.';
        $fee = 'For all Canadian Visa<br><strong>Licensed Immigration Consultant or Lawyer Fees: <span class="fee-price">CAD 500</span></strong>';
    }

    return <<<HTML
<div class="canada-visa-notice" role="note">
  <div class="canada-visa-notice-fee">{$fee}</div>
  <div class="canada-visa-notice-title">{$title}</div>
  <p class="canada-visa-notice-body">{$body}</p>
</div>
HTML;
}

/**
 * Fee line text for package fee lists (web/PDF).
 */
function pcvc_canada_consultant_fee_line(string $lang = 'en'): string
{
    if (strtolower(trim($lang)) === 'fr') {
        return PCVC_CANADA_CONSULTANT_FEE_NAME_FR . ': CAD 500';
    }
    return PCVC_CANADA_CONSULTANT_FEE_NAME . ': CAD 500';
}

/**
 * PDF-only important notice line (picked up by contractPdfRenderPackageLines).
 */
function pcvc_canada_consultant_important_line(string $lang = 'en'): string
{
    if (strtolower(trim($lang)) === 'fr') {
        return 'IMPORTANT NOTICE: Avis important – En vigueur à compter de janvier 2025 — Dans le cadre de nos efforts continus visant à améliorer notre taux d’approbation des visas, les demandes de visa seront examinées et soumises professionnellement par des consultants en immigration canadiens agréés ou des avocats sous leurs titres de représentants autorisés.';
    }
    return 'IMPORTANT NOTICE: Important Notice – Effective January 2025 — As part of our ongoing efforts to improve our visa approval rate, visa applications will be professionally reviewed and submitted by licensed Canadian immigration consultants or lawyers under their authorized representative credentials.';
}

/**
 * Letterhead / footer image paths (Parrot letterhead shared with other contracts).
 *
 * @return array{letterhead:string,footer:string}
 */
function pcvc_student_contract_letterhead_paths(): array
{
    $root = dirname(__DIR__);
    return [
        'letterhead' => $root . '/assets/qatar-contract/letterhead.png',
        'footer' => $root . '/assets/qatar-contract/letter-footer.png',
    ];
}

function pcvc_student_contract_letterhead_src(string $which = 'letterhead'): string
{
    $paths = pcvc_student_contract_letterhead_paths();
    $path = $paths[$which] ?? $paths['letterhead'];
    if (!is_file($path)) {
        return '';
    }
    return 'assets/qatar-contract/' . ($which === 'footer' ? 'letter-footer.png' : 'letterhead.png');
}

function pcvc_student_contract_letterhead_data_uri(string $which = 'letterhead'): string
{
    $paths = pcvc_student_contract_letterhead_paths();
    $path = $paths[$which] ?? $paths['letterhead'];
    if (!is_file($path)) {
        return '';
    }
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return '';
    }
    return 'data:image/png;base64,' . base64_encode($raw);
}
