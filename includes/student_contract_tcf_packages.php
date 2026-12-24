<?php
require_once __DIR__ . '/../helpers/tcf_coaching_packages.php';

$tcfEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$tcfFrench = $tcfContractLanguage === 'fr';
$tcfPackages = pcvc_tcf_coaching_packages($tcfContractLanguage);
if ($isSigned) {
    if (!isset($tcfPackages[$selectedPackageCode])) {
        return;
    }
    $tcfPackages = [$selectedPackageCode => $tcfPackages[$selectedPackageCode]];
}
$tcfGroup = reset($tcfPackages);
?>
<div class="package-item tcf-package-group" role="group" aria-labelledby="tcf-package-heading">
  <strong id="tcf-package-heading">
    <?= pcvc_country_flag('ca') ?> <?= $tcfEscape($tcfGroup['heading']) ?>
  </strong>
  <p style="margin:8px 0 0"><?= $tcfEscape($tcfGroup['description']) ?></p>

  <?php foreach ($tcfPackages as $code => $coaching): ?>
  <div style="margin-top:12px;padding-top:10px;border-top:1px solid #dbe7df">
    <label class="package-label">
      <input type="radio" name="package" value="<?= $tcfEscape($code) ?>"
        onclick="showPkg('<?= $tcfEscape($code) ?>')"<?= $isSigned ? ' checked disabled' : '' ?>>
      <span class="package-label-text"><?= $tcfEscape($coaching['section']) ?> <span hidden><?= $tcfEscape($coaching['heading']) ?> – </span><?= $tcfEscape($coaching['level']) ?></span>
    </label>
    <p style="margin:4px 0 4px 30px">
      <strong><?= $tcfFrench ? 'Total de la formule' : 'Total package' ?></strong>
      <strong class="fee-price"><?= $tcfEscape($coaching['total']) ?></strong>
    </p>
    <ul style="margin:0 0 0 30px;padding-left:16px">
    <?php foreach ($coaching['deadlines'] as $deadline): ?>
      <li><span class="fee-price"><?= $tcfEscape($coaching['installment_label']) ?></span> <?= $tcfEscape($deadline) ?></li>
    <?php endforeach; ?>
    </ul>
  </div>
  <?php endforeach; ?>

  <p style="margin:12px 0 0"><?= $tcfEscape($tcfGroup['objective']) ?></p>
  <p style="margin:4px 0 0">
    <?= $isSigned
        ? ($tcfFrench ? 'Formule payable en deux versements égaux.' : 'This package is payable in two equal installments.')
        : ($tcfFrench ? 'Les deux formules sont payables en deux versements égaux.' : 'Both packages are payable in two equal installments.') ?>
  </p>
</div>
