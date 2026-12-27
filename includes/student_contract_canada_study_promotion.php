<?php
require_once __DIR__ . '/../helpers/canada_study_promotion.php';
$canadaStudyPromotion = pcvc_canada_study_promotion($canadaStudyPromotionLanguage);
$promoEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$promoCode = $promoEscape(PCVC_CANADA_STUDY_PROMOTION_CODE);
?>
<div class="package-item">
  <label class="package-label">
    <input type="radio" name="package" value="<?= $promoCode ?>" onclick="showPkg('<?= $promoCode ?>')">
    <span class="package-label-text"><?= pcvc_country_flag('ca') ?> <?= $promoEscape($canadaStudyPromotion['title']) ?></span>
  </label>
  <div id="<?= $promoCode ?>" class="package-details">
    <ul>
      <?php foreach ($canadaStudyPromotion['lines'] as $line): ?>
        <li><?= $promoEscape($line) ?></li>
      <?php endforeach; ?>
    </ul>
    <strong><?= $promoEscape($canadaStudyPromotion['total_label']) ?>: <?= $promoEscape($canadaStudyPromotion['total']) ?></strong>
  </div>
</div>
