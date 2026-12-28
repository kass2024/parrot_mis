<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$catalog = require dirname(__DIR__) . '/catalog.php';
$destinationKey = static fn(string $country): string => strtolower(str_replace(' ', '-', $country));
$promotion = [];
foreach ($catalog['promotion'] as [$id, $key, $title, $location, $pay, $summary]) {
    $package = $catalog['packages'][$key];
    $country = $package['country'];
    $promotion[] = compact('id', 'title', 'location', 'pay', 'summary', 'country') + [
        'destination' => $destinationKey($country),
        'route' => $package['route'],
        'documents' => $package['documents'],
        'promotion' => array_intersect_key($package, array_flip(['type', 'total', 'installments', 'benefits', 'eligibility'])),
    ];
}
$other = [];
foreach ($catalog['other'] as [$id, $country, $title, $location, $pay, $summary, $route, $documents]) {
    $other[] = compact('id', 'country', 'title', 'location', 'pay', 'summary', 'route', 'documents') + [
        'destination' => $destinationKey($country),
    ];
}
echo json_encode(compact('promotion', 'other'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;
