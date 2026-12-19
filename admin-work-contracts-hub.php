<?php
declare(strict_types=1);

session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['admin_id']) && empty($_SESSION['id'])) {
    http_response_code(403);
    exit('Unauthorized access');
}

$countries = [
    [
        'key' => 'dubai',
        'country' => 'Dubai (UAE)',
        'title' => 'Dubai – Work Contract',
        'badge' => 'UAE',
        'desc' => 'Issue signing links, review signed contracts, and record Dubai work invoices.',
        'actions' => [
            ['label' => 'Issue Contract Link', 'url' => 'admin-generate-dubai-contract.php', 'style' => 'primary'],
            ['label' => 'View Signed Contracts', 'url' => 'admin-dubai-contracts.php?view=signed', 'style' => 'secondary'],
            ['label' => 'Record Invoice', 'url' => 'dubai-record-invoice.php', 'style' => 'outline'],
        ],
    ],
    [
        'key' => 'czech',
        'country' => 'Czech Republic',
        'title' => 'Czech Republic – Work Permit',
        'badge' => 'Europe',
        'desc' => 'Issue Czech work permit agreements, view signed contracts, and record invoices.',
        'actions' => [
            ['label' => 'Issue Contract Link', 'url' => 'admin-generate-czech-contract.php', 'style' => 'primary'],
            ['label' => 'View Signed Contracts', 'url' => 'admin-czech-contracts.php?view=signed', 'style' => 'secondary'],
            ['label' => 'Record Invoice', 'url' => 'czech-record-invoice.php', 'style' => 'outline'],
        ],
    ],
    [
        'key' => 'qatar',
        'country' => 'Qatar',
        'title' => 'Qatar – Work Contract',
        'badge' => 'Middle East',
        'desc' => 'Issue English or French Qatar work contracts and manage signed agreements.',
        'actions' => [
            ['label' => 'Issue Link (English)', 'url' => 'admin-generate-qatar-contract.php', 'style' => 'primary'],
            ['label' => 'Issue Link (French)', 'url' => 'admin-generate-qatar-contract-french.php', 'style' => 'primary'],
            ['label' => 'View Signed Contracts', 'url' => 'admin-qatar-contracts.php?view=signed', 'style' => 'secondary'],
            ['label' => 'Record Invoice', 'url' => 'work-contract-record-invoice.php?country=qatar', 'style' => 'outline'],
        ],
    ],
    [
        'key' => 'poland',
        'country' => 'Poland',
        'title' => 'Poland – Work Contract',
        'badge' => 'Europe',
        'desc' => 'Poland Work Client Service Agreement (EUR 3,500 package: 1,000 + 1,500 + 1,000).',
        'actions' => [
            ['label' => 'Issue Contract Link', 'url' => 'admin-generate-poland-contract.php', 'style' => 'primary'],
            ['label' => 'View Signed Contracts', 'url' => 'admin-poland-contracts.php?view=signed', 'style' => 'secondary'],
            ['label' => 'Record Invoice', 'url' => 'work-contract-record-invoice.php?country=poland', 'style' => 'outline'],
        ],
    ],
    [
        'key' => 'sponsored_poland',
        'country' => 'Sponsored Poland',
        'title' => 'Sponsored Poland – Work Contract',
        'badge' => 'Europe',
        'desc' => 'Sponsored Recruitment Service Agreement (EUR 3,500 in 3 installments: 1,000 + 1,500 + 1,000).',
        'actions' => [
            ['label' => 'Issue Contract Link', 'url' => 'admin-generate-poland-contract.php', 'style' => 'primary'],
            ['label' => 'View Signed Contracts', 'url' => 'admin-poland-contracts.php?view=signed', 'style' => 'secondary'],
            ['label' => 'Record Invoice', 'url' => 'work-contract-record-invoice.php?country=poland', 'style' => 'outline'],
        ],
    ],
    [
        'key' => 'sponsored_netherlands',
        'country' => 'Sponsored Netherlands',
        'title' => 'Sponsored Netherlands – Work Contract',
        'badge' => 'Europe',
        'desc' => 'Sponsored Recruitment Service Agreement (EUR 3,500 package: 1,000 + 1,500 + 1,000).',
        'actions' => [
            ['label' => 'Issue Contract Link', 'url' => 'admin-generate-sponsored-netherlands-contract.php', 'style' => 'primary'],
            ['label' => 'View Signed Contracts', 'url' => 'admin-sponsored-netherlands-contracts.php?view=signed', 'style' => 'secondary'],
            ['label' => 'Record Invoice', 'url' => 'work-contract-record-invoice.php?country=sponsored_netherlands', 'style' => 'outline'],
        ],
    ],
    [
        'key' => 'portugal',
        'country' => 'Portugal',
        'title' => 'Portugal – Warehouse Recruitment',
        'badge' => 'Europe',
        'desc' => 'Warehouse Worker Recruitment Service Agreement with a 50% discount. The GBP 2,400 package is split into GBP 700, GBP 1,000, and GBP 700.',
        'actions' => [
            ['label' => 'Issue Contract Link', 'url' => 'admin-portugal-contracts.php?issue=1', 'style' => 'primary'],
            ['label' => 'View Signed Contracts', 'url' => 'admin-portugal-contracts.php?view=signed', 'style' => 'secondary'],
            ['label' => 'Record Invoice', 'url' => 'work-contract-record-invoice.php?country=portugal', 'style' => 'outline'],
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Work Contracts by Country</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
:root {
  --green: #2f5d28;
  --green-dark: #1f421a;
  --bg: #eef5ec;
  --border: #d7e4d3;
  --text: #1c1917;
  --muted: #57534e;
}
* { box-sizing: border-box; }
body {
  margin: 0;
  padding: 24px 18px 40px;
  background: var(--bg);
  font-family: "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, sans-serif;
  color: var(--text);
}
.wrap {
  max-width: 1120px;
  margin: 0 auto;
}
.topbar {
  background: #fff;
  border-radius: 14px;
  padding: 20px 24px;
  box-shadow: 0 8px 24px rgba(28,25,23,.06);
  border-top: 4px solid var(--green);
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 20px;
}
.topbar h1 {
  margin: 0 0 4px;
  font-size: 22px;
  color: var(--green);
}
.topbar p {
  margin: 0;
  font-size: 14px;
  color: var(--muted);
}
.filter-box {
  display: flex;
  gap: 10px;
  align-items: center;
  flex-wrap: wrap;
}
.filter-box label {
  font-size: 13px;
  font-weight: 600;
  color: var(--green);
}
.filter-box select {
  padding: 9px 14px;
  border: 1px solid var(--border);
  border-radius: 8px;
  font-size: 14px;
  background: #fff;
  color: var(--text);
  min-width: 230px;
}
.grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 18px;
}
.card {
  background: #fff;
  border-radius: 14px;
  padding: 20px;
  box-shadow: 0 8px 24px rgba(28,25,23,.06);
  border: 1px solid var(--border);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}
.card.hidden { display: none; }
.card-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
  margin-bottom: 8px;
}
.card h2 {
  margin: 0;
  font-size: 17px;
  color: var(--green);
}
.badge {
  background: #eef5ec;
  color: var(--green);
  font-size: 11px;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 999px;
  white-space: nowrap;
}
.card p {
  margin: 0 0 16px;
  font-size: 13.5px;
  color: var(--muted);
  line-height: 1.5;
}
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.btn {
  display: inline-block;
  text-decoration: none;
  padding: 8px 13px;
  border-radius: 8px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  border: 1px solid transparent;
  transition: opacity .15s, background .15s;
}
.btn:hover { opacity: .92; }
.btn-primary {
  background: var(--green);
  color: #fff;
}
.btn-secondary {
  background: #1f4fd8;
  color: #fff;
}
.btn-outline {
  background: #fff;
  color: var(--green);
  border-color: var(--green);
}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div>
      <h1>Work Contracts</h1>
      <p>Select a country below to issue a signing link or view signed work contracts.</p>
    </div>
    <div class="filter-box">
      <label for="countryFilter">Country:</label>
      <select id="countryFilter">
        <option value="all">All Countries (<?= count($countries) ?>)</option>
        <?php foreach ($countries as $c): ?>
          <option value="<?= htmlspecialchars($c['key'], ENT_QUOTES, 'UTF-8') ?>">
            <?= htmlspecialchars($c['country'], ENT_QUOTES, 'UTF-8') ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <div class="grid" id="countryGrid">
    <?php foreach ($countries as $c): ?>
      <div class="card" data-country="<?= htmlspecialchars($c['key'], ENT_QUOTES, 'UTF-8') ?>">
        <div>
          <div class="card-head">
            <h2><?= htmlspecialchars($c['title'], ENT_QUOTES, 'UTF-8') ?></h2>
            <span class="badge"><?= htmlspecialchars($c['badge'], ENT_QUOTES, 'UTF-8') ?></span>
          </div>
          <p><?= htmlspecialchars($c['desc'], ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div class="actions">
          <?php foreach ($c['actions'] as $a): ?>
            <a class="btn btn-<?= htmlspecialchars($a['style'], ENT_QUOTES, 'UTF-8') ?>"
               href="<?= htmlspecialchars($a['url'], ENT_QUOTES, 'UTF-8') ?>">
              <?= htmlspecialchars($a['label'], ENT_QUOTES, 'UTF-8') ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
document.getElementById('countryFilter').addEventListener('change', function () {
  const val = this.value;
  document.querySelectorAll('#countryGrid .card').forEach(function (card) {
    card.classList.toggle('hidden', val !== 'all' && card.dataset.country !== val);
  });
});
</script>
</body>
</html>
