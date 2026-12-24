<?php
declare(strict_types=1);

function pcvc_tcf_coaching_packages(string $language = 'en'): array
{
    $french = $language === 'fr';
    $heading = $french ? 'Canada – Entrée express : coaching en français' : 'Canada – Express Entry French Coaching';
    $description = $french
        ? 'Coaching en français avec des francophones natifs, visant le niveau NCLC 7 ou supérieur au TCF Canada.'
        : 'French language coaching with native French speakers, targeting NCLC 7 or above in TCF Canada.';
    $objective = $french
        ? 'Objectif : atteindre le niveau de français requis pour la sélection d’Entrée express dans la catégorie de compétence linguistique en français et renforcer votre parcours vers la résidence permanente au Canada.'
        : 'Objective: achieve the French language proficiency required for French-language category-based Express Entry selection and strengthen your pathway to Canadian permanent residence.';
    $deadlines = $french
        ? ['À payer avant le début du coaching.', 'À payer 72 heures avant de passer l’examen du TCF Canada.']
        : ['Payable before starting the coaching.', 'Payable 72 hours before taking the TCF Canada examination.'];

    $section = '7.13';
    $currency = 'USD';
    $options = [
        'p7tcf1' => [2250, $french ? 'Formule 1 : connaissances de base en français' : 'Package 1: Basic French knowledge'],
        'p7tcf2' => [3000, $french ? 'Formule 2 : débutants complets' : 'Package 2: Complete beginners'],
    ];
    $format = static fn(int $amount): string => $currency . ' ' . number_format($amount, 0, '.', ',');
    $packages = [];
    foreach ($options as $code => [$installment, $level]) {
        $name = $heading . ' – ' . $level;
        $packages[$code] = [
            'section' => $section,
            'currency' => $currency,
            'level' => $level,
            'heading' => $heading,
            'description' => $description,
            'objective' => $objective,
            'name' => $name,
            'title' => $section . ' ' . $name . ' (' . $currency . ')',
            'installment' => $installment,
            'installment_label' => $format($installment),
            'deadlines' => $deadlines,
            'total' => $format($installment * 2),
            'lines' => [
                $description,
                $format($installment) . ' — ' . $deadlines[0],
                $format($installment) . ' — ' . $deadlines[1],
                $objective,
                $french ? 'Formule payable en deux versements égaux.' : 'This package is payable in two equal installments.',
            ],
        ];
    }
    return $packages;
}
