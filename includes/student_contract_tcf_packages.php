<?php
require_once __DIR__ . '/../helpers/tcf_coaching_packages.php';

$tcfEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
foreach (pcvc_tcf_coaching_packages($tcfContractLanguage) as $code => $coaching):
    [$section, $title] = explode(' ', $coaching['title'], 2);
?>
<div class="package-item">
  <label class="package-label">
    <input type="radio" name="package" onclick="showPkg('<?= $tcfEscape($code) ?>')">
    <?= $tcfEscape($section) ?> <?= pcvc_country_flag('ca') ?> <?= $tcfEscape($title) ?>
  </label>
  <div id="<?= $tcfEscape($code) ?>" class="package-details">
    <?php foreach ($coaching['lines'] as $line): ?>
    <?= $tcfEscape($line) ?><br>
    <?php endforeach; ?>
    <strong><?= $tcfContractLanguage === 'fr' ? 'Total de la formule' : 'Total package' ?>: <?= $tcfEscape($coaching['total']) ?></strong>
  </div>
</div>
<?php endforeach; ?>
