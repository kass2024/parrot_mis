<?php
declare(strict_types=1);

const PCVC_CANADA_STUDY_PROMOTION_CODE = 'p75promo';

function pcvc_canada_study_promotion(string $language): array
{
    $french = $language === 'fr';
    return [
        'title' => $french
            ? '7.3A Études au Canada – Tarifs promotionnels'
            : '7.3A Study in Canada – Promotional Fee Structure',
        'lines' => $french ? [
            'Frais d’inscription et de dossier : CAD 450 (à payer).',
            'Frais de service : CAD 2,050, entièrement offerts.',
            'Économies totales : CAD 2,050.',
        ] : [
            'Registration and application fees: CAD 450 (payable).',
            'Service fees: CAD 2,050, 100% waived.',
            'Total savings: CAD 2,050.',
        ],
        'total' => 'CAD 450',
        'total_label' => $french ? 'Total à payer' : 'Total payable',
    ];
}
