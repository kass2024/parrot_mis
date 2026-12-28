<?php
declare(strict_types=1);

$catalog = require __DIR__ . '/catalog.php';
$offers = [];
foreach ($catalog['promotion'] as [$id, $packageKey, $title, $location, $pay, $summary]) {
    $package = $catalog['packages'][$packageKey];
    $offers[] = compact('id', 'title', 'location', 'pay', 'summary', 'package') + $package;
}
foreach ($catalog['other'] as [$id, $country, $title, $location, $pay, $summary, $route, $documents]) {
    $offers[] = compact('id', 'country', 'title', 'location', 'pay', 'summary', 'route', 'documents') + ['package' => null];
}
$countries = array_values(array_unique(array_column($offers, 'country')));
sort($countries);
$e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$money = static fn(int $amount): string => '€' . number_format($amount);
$stages = ['Before lawful services begin', 'After verified employment documents', 'After visa approval'];
$contact = 'infos@visaconsultantcanada.com';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Work Abroad Offers | Parrot Canada Visa Consultant</title>
    <meta name="description" content="Browse work abroad opportunities by country. Compare job roles, advertised pay, paperwork timelines and Poland and Serbia promotion terms.">
    <link rel="stylesheet" href="catalog.css?v=<?= filemtime(__DIR__ . '/catalog.css') ?>">
    <script src="catalog.js?v=<?= filemtime(__DIR__ . '/catalog.js') ?>" defer></script>
</head>
<body>
<a class="skip-link" href="#jobs">Skip to jobs</a>
<header class="site-header">
    <div class="shell header-inner">
        <a class="wordmark" href="./">Parrot Canada <span>Visa Consultant</span></a>
        <nav aria-label="Main navigation">
            <a href="#jobs">Browse offers</a>
            <a href="#how-to-apply">How to apply</a>
        </nav>
    </div>
</header>
<main class="shell">
    <section class="hero" aria-labelledby="page-title">
        <div>
            <span class="eyebrow">International employment</span>
            <h1 id="page-title">Work abroad offers</h1>
            <p>Explore roles by destination and compare advertised pay, document timelines and service terms.</p>
        </div>
        <div class="hero-promotion">
            <span class="tag">New promotion</span>
            <strong>Poland &amp; Serbia</strong>
            <p>Seasonal agriculture, warehousing, production, driving and welding.</p>
            <a href="#jobs" data-filter="promotion">Explore 13 roles <span aria-hidden="true">→</span></a>
        </div>
    </section>
    <section id="jobs" aria-labelledby="jobs-heading">
        <div class="section-heading">
            <h2 id="jobs-heading">Find an offer</h2>
            <p id="results-count" aria-live="polite"><?= count($offers) ?> offers</p>
        </div>
        <form class="filters" aria-label="Filter offers" hidden>
            <label for="search">Search
                <input id="search" type="search" placeholder="Role, city or country" autocomplete="off">
            </label>
            <label for="country">Country
                <select id="country">
                    <option value="">All destinations</option>
                    <?php foreach ($countries as $country): ?><option><?= $e($country) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="toggle"><input type="checkbox" id="promotion"> New promotion only</label>
        </form>
        <p id="empty-results" class="empty" hidden>No offers match your filters. <button type="button" id="clear">Clear filters</button></p>
        <div class="offers">
            <?php foreach ($offers as $offer):
                $package = $offer['package'];
                $country = $offer['country'];
                $subject = "Work Abroad inquiry: {$offer['title']} – {$country}";
                $mail = 'mailto:' . $contact . '?subject=' . rawurlencode($subject);
            ?>
            <article class="offer<?= $package ? ' featured' : '' ?>" id="<?= $e($offer['id']) ?>" data-country="<?= $e($country) ?>">
                <header class="card-head">
                    <div class="destination">
                        <span class="country-mark <?= $e(substr($offer['id'], 0, 2)) ?>" aria-hidden="true"><?= $e(strtoupper(substr($offer['id'], 0, 2))) ?></span>
                        <span><?= $e($country) ?> <span class="location">· <?= $e($offer['location']) ?></span></span>
                    </div>
                    <?php if ($package): ?><span class="tag">New promotion</span><?php endif; ?>
                </header>
                <h3><?= $e($offer['title']) ?></h3>
                <p class="description"><?= $e($offer['summary']) ?></p>
                <dl class="facts">
                    <div><dt>Advertised pay</dt><dd><?= $e($offer['pay']) ?></dd></div>
                    <div><dt>Visa / permit</dt><dd><?= $e($offer['route']) ?></dd></div>
                    <div><dt>Document preparation</dt><dd><?= $e($offer['documents']) ?></dd></div>
                    <div class="price"><dt><?= $package ? 'Service fee cap' : 'Service costs' ?></dt><dd><?= $package ? $money($package['total']) : 'Request a written quote' ?></dd></div>
                </dl>
                <details>
                    <summary>View offer details</summary>
                    <div class="details-body">
                        <?php if ($package): ?>
                            <h4><?= $e($package['type']) ?></h4>
                            <p><?= $e($package['benefits']) ?> <?= $e($package['eligibility']) ?></p>
                            <h4>Maximum installment amounts</h4>
                            <dl class="installments">
                                <?php foreach ($package['installments'] as $index => $amount): ?>
                                    <div><dt><?= $e($stages[$index]) ?></dt><dd><?= $money($amount) ?></dd></div>
                                <?php endforeach; ?>
                            </dl>
                            <p>These amounts apply to lawful, itemized services and permitted costs. Ask for written pricing before paying.</p>
                        <?php else: ?>
                            <p>Ask about applicant eligibility, required paperwork, accommodation and current vacancies for this role. Request an itemized quote before paying.</p>
                        <?php endif; ?>
                        <a class="inquire" href="<?= $e($mail) ?>">Ask about this role <span aria-hidden="true">→</span></a>
                    </div>
                </details>
            </article>
            <?php endforeach; ?>
        </div>
    </section>
    <section id="how-to-apply" class="guide" aria-labelledby="guide-heading">
        <h2 id="guide-heading">How to apply</h2>
        <ol>
            <li><strong>Choose one role.</strong> Open its details and request a screening. Prepare your passport, CV, photo and any required licences or qualifications.</li>
            <li><strong>Review the terms in writing.</strong> Confirm the employer, pay, hours, deductions, benefits, required permits and lawful itemized service costs before paying or accepting a role.</li>
            <li><strong>Wait for authorization.</strong> Document-preparation estimates are separate from visa decision times. Employment and visa approval remain subject to the employer and authorities.</li>
        </ol>
        <p>For the promotion, the final installment is due only after visa approval. Unearned charges, prohibited charges and amounts related to non-delivery, false documents or company breach are refundable as provided in the agreement.</p>
        <a href="mailto:<?= $e($contact) ?>">Contact Parrot Canada</a>
    </section>
</main>
<footer class="site-footer"><div class="shell">Parrot Canada Visa Consultant Co. Ltd.</div></footer>
</body>
</html>
