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
<div class="package-item tcf-package-group">
  <label class="package-label">
    <input type="radio" name="package" value="p7tcf" onclick="showPkg('p7tcf')"<?= $isSigned ? ' checked disabled' : '' ?>>
    <span class="package-label-text">
      <?= $tcfEscape($tcfGroup['section']) ?> <?= pcvc_country_flag('ca') ?> <?= $tcfEscape($tcfGroup['heading']) ?>
    </span>
  </label>

  <div id="p7tcf" class="package-details" data-prices-highlighted="1">
    <p><?= $tcfEscape($tcfGroup['description']) ?></p>

    <label for="tcf-package-tier">
      <strong><?= $tcfFrench ? 'Formule de coaching' : 'Coaching tier' ?></strong>
    </label>
    <select id="tcf-package-tier" style="display:block;width:100%;min-height:44px;font:inherit"<?= $isSigned ? ' disabled' : '' ?>>
      <?php if (!$isSigned): ?>
        <option value=""><?= $tcfFrench ? 'Voir les deux formules' : 'Show both tiers' ?></option>
      <?php endif; ?>
      <?php foreach ($tcfPackages as $code => $coaching): ?>
        <option value="<?= $tcfEscape($code) ?>" data-package-label="<?= $tcfEscape($coaching['title']) ?>"<?= $selectedPackageCode === $code ? ' selected' : '' ?>>
          <?= $tcfEscape($coaching['level']) ?> (<?= $tcfEscape($coaching['total']) ?>)
        </option>
      <?php endforeach; ?>
    </select>

    <?php foreach ($tcfPackages as $code => $coaching): ?>
    <div data-coaching-tier="<?= $tcfEscape($code) ?>" style="margin-top:12px;padding-top:10px;border-top:1px solid #dbe7df">
      <strong><?= $tcfEscape($coaching['level']) ?></strong>
      <p style="margin:4px 0">
        <?= $tcfFrench ? 'Total de la formule' : 'Total package' ?>
        <span class="fee-price"><?= $tcfEscape($coaching['total']) ?></span>
      </p>
      <ul style="margin:0;padding-left:20px">
        <?php foreach ($coaching['deadlines'] as $deadline): ?>
          <li><span class="fee-price"><?= $tcfEscape($coaching['installment_label']) ?></span> <?= $tcfEscape($deadline) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endforeach; ?>

    <p style="margin:12px 0 0"><?= $tcfEscape($tcfGroup['objective']) ?></p>
    <p style="margin:4px 0 0">
      <?= $tcfFrench ? 'Paiement en deux versements égaux.' : 'Payment is made in two equal installments.' ?>
    </p>
  </div>
</div>
<script>
(() => {
  const picker = document.getElementById('tcf-package-tier');
  const details = document.querySelectorAll('#p7tcf [data-coaching-tier]');
  const updateDetails = () => {
    const selectedTier = picker.value;
    details.forEach(panel => {
      panel.hidden = selectedTier !== '' && panel.dataset.coachingTier !== selectedTier;
    });
  };

  picker.addEventListener('change', updateDetails);
  updateDetails();
})();
</script>
