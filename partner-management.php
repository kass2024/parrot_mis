<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/canada_partner_monitor.php';
require_once __DIR__ . '/includes/company_branding.php';

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}
pcvc_require_staff_or_superadmin($conn);
canada_partner_ensure_schema($conn);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$notice = (string) ($_SESSION['partner_mgmt_notice'] ?? '');
unset($_SESSION['partner_mgmt_notice']);
$editId = (int) ($_GET['edit'] ?? 0);
$search = trim((string) ($_GET['q'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_token'], $token)) {
        $error = 'The form expired. Refresh and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? 'save');
        try {
            if ($action === 'delete') {
                $deleted = canada_partner_delete($conn, (int) ($_POST['id'] ?? 0));
                $_SESSION['partner_mgmt_notice'] = 'Deleted partner ' . (string) ($deleted['name'] ?? '') . '.';
                header('Location: partner-management.php');
                exit;
            }
            $savedId = canada_partner_save($conn, $_POST, (int) ($_POST['id'] ?? 0));
            $_SESSION['partner_mgmt_notice'] = ((int) ($_POST['id'] ?? 0) > 0)
                ? 'Partner profile updated.'
                : 'Partner profile saved.';
            header('Location: partner-management.php?edit=' . $savedId);
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $editId = (int) ($_POST['id'] ?? 0);
        }
    }
}

$partners = canada_partner_partners($conn);
$editing = $editId > 0 ? canada_partner_get($conn, $editId) : null;
if ($editing === null && $error !== '' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $editing = [
        'id' => $editId,
        'name' => (string) ($_POST['name'] ?? ''),
        'service_name' => (string) ($_POST['service_name'] ?? 'Partner services'),
        'email' => (string) ($_POST['email'] ?? ''),
        'phone' => (string) ($_POST['phone'] ?? ''),
        'location' => (string) ($_POST['location'] ?? ''),
        'city' => (string) ($_POST['city'] ?? ''),
        'website' => (string) ($_POST['website'] ?? ''),
        'username' => (string) ($_POST['username'] ?? ''),
        'password_plain' => (string) ($_POST['password'] ?? ''),
        'contract_details' => (string) ($_POST['contract_details'] ?? ''),
        'commission_type' => (string) ($_POST['commission_type'] ?? 'percent'),
        'commission_value' => (string) ($_POST['commission_value'] ?? '25'),
        'notes' => (string) ($_POST['notes'] ?? ''),
        'active' => ((string) ($_POST['active'] ?? '1') === '1') ? 1 : 0,
    ];
}

$needle = strtolower($search);
$list = array_values(array_filter($partners, static function (array $p) use ($needle): bool {
    if ($needle === '') {
        return true;
    }
    $hay = strtolower(implode(' ', [
        (string) ($p['name'] ?? ''),
        (string) ($p['email'] ?? ''),
        (string) ($p['phone'] ?? ''),
        (string) ($p['location'] ?? ''),
        (string) ($p['city'] ?? ''),
        (string) ($p['website'] ?? ''),
        (string) ($p['username'] ?? ''),
        (string) ($p['service_name'] ?? ''),
    ]));

    return str_contains($hay, $needle);
}));

$brand = defined('PCVC_BRAND_PRIMARY') ? PCVC_BRAND_PRIMARY : '#15803d';
$company = defined('PCVC_COMPANY_DISPLAY_NAME') ? (string) PCVC_COMPANY_DISPLAY_NAME : 'Parrot Canada';

$form = [
    'id' => (int) ($editing['id'] ?? 0),
    'name' => (string) ($editing['name'] ?? ''),
    'service_name' => (string) ($editing['service_name'] ?? 'Partner services'),
    'email' => (string) ($editing['email'] ?? ''),
    'phone' => (string) ($editing['phone'] ?? ''),
    'location' => (string) (($editing['location'] ?? '') !== '' ? $editing['location'] : ($editing['city'] ?? '')),
    'website' => (string) ($editing['website'] ?? ''),
    'username' => (string) ($editing['username'] ?? ''),
    'password' => '',
    'contract_details' => (string) ($editing['contract_details'] ?? ''),
    'commission_type' => (string) ($editing['commission_type'] ?? 'percent'),
    'commission_value' => (string) ($editing['commission_value'] ?? '25'),
    'notes' => (string) ($editing['notes'] ?? ''),
    'active' => (int) ($editing['active'] ?? 1),
];
$hasStoredPassword = $form['id'] > 0 && trim((string) ($editing['password_plain'] ?? '')) !== '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Partner Management</title>
<style>
@import url("https://fonts.googleapis.com/css2?family=Sora:wght@600;700;800&family=Manrope:wght@500;600;700;800&display=swap");
:root {
  --ink:#10231a; --muted:#5b6b63; --line:#d5e4db; --green:<?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?>;
  --deep:#0f5132; --soft:#eef7f1; --danger:#b42318; --shadow:0 18px 40px rgba(16,35,26,.07);
}
* { box-sizing:border-box; }
body {
  margin:0; color:var(--ink); font-family:Manrope,system-ui,sans-serif;
  background:
    radial-gradient(900px 380px at 0% -10%, rgba(21,128,61,.13), transparent 55%),
    linear-gradient(180deg,#f4f8f5,#eef3f0);
  min-height:100vh;
}
.wrap { max-width:1220px; margin:0 auto; padding:24px 18px 56px; }
.hero {
  display:flex; justify-content:space-between; gap:16px; align-items:flex-end;
  margin-bottom:16px; padding:18px; border:1px solid var(--line); border-radius:22px;
  background:linear-gradient(135deg, rgba(255,255,255,.94), rgba(238,247,241,.9));
  box-shadow:var(--shadow);
}
.kicker { font:800 11px/1 Sora,Manrope,sans-serif; letter-spacing:.08em; text-transform:uppercase; color:var(--deep); margin-bottom:8px; }
.hero h1 { margin:0; font:800 clamp(1.5rem,2.3vw,1.95rem)/1.1 Sora,Manrope,sans-serif; letter-spacing:-.04em; }
.hero p { margin:8px 0 0; color:var(--muted); font-weight:650; font-size:14px; max-width:56ch; }
.grid { display:grid; grid-template-columns:minmax(0,1.05fr) minmax(0,.95fr); gap:16px; align-items:start; }
.card { background:#fff; border:1px solid var(--line); border-radius:20px; padding:20px; box-shadow:var(--shadow); }
.card h2 { margin:0; font:800 1.05rem/1.2 Sora,Manrope,sans-serif; letter-spacing:-.03em; }
.sub { margin:6px 0 0; color:var(--muted); font-size:13px; font-weight:650; }
.head { display:flex; justify-content:space-between; gap:12px; align-items:flex-start; margin-bottom:14px; }
.pill { background:var(--soft); border:1px solid #c8e6d3; color:var(--deep); border-radius:999px; padding:7px 12px; font:800 12px Manrope,sans-serif; white-space:nowrap; }
label { display:block; font-size:11px; font-weight:800; letter-spacing:.04em; text-transform:uppercase; color:var(--muted); margin:0 0 7px; }
input, select, textarea {
  width:100%; border:1px solid var(--line); border-radius:12px; padding:12px 13px;
  font:650 14px Manrope,sans-serif; color:var(--ink); background:#fff;
}
input:focus, select:focus, textarea:focus { outline:none; border-color:#86efac; box-shadow:0 0 0 4px rgba(21,128,61,.12); }
textarea { min-height:110px; resize:vertical; }
.field { margin-bottom:13px; }
.row2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.pw-wrap { position:relative; }
.pw-wrap input { padding-right:84px; }
.pw-toggle {
  position:absolute; right:8px; top:50%; transform:translateY(-50%);
  border:1px solid var(--line); background:#fff; border-radius:8px; padding:6px 9px;
  font:800 11px Manrope,sans-serif; cursor:pointer; color:var(--ink);
}
.hint { margin:6px 0 0; color:var(--muted); font-size:12px; font-weight:650; }
.actions { display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; margin-top:14px; }
.btn, button {
  border:0; border-radius:11px; padding:11px 14px; font:800 13px Manrope,sans-serif;
  cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:6px;
}
.btn-primary, button.primary { background:var(--green); color:#fff; box-shadow:0 10px 20px rgba(21,128,61,.18); }
.btn-ghost, button.ghost { background:#fff; color:var(--ink); border:1px solid var(--line); }
.btn-danger, button.danger { background:var(--danger); color:#fff; }
.search-bar { display:flex; gap:8px; margin-bottom:12px; }
.partner {
  border:1px solid var(--line); border-radius:16px; padding:14px; margin-top:10px;
  background:linear-gradient(180deg,#fcfefd,#fff);
}
.partner h3 { margin:0 0 4px; font:800 15px/1.25 Sora,Manrope,sans-serif; }
.meta { color:var(--muted); font-size:13px; font-weight:650; word-break:break-word; }
.meta a { color:var(--deep); font-weight:800; text-decoration:none; }
.meta a:hover { text-decoration:underline; }
.chips { display:flex; flex-wrap:wrap; gap:6px; margin-top:10px; }
.chip { background:var(--soft); border:1px solid #c8e6d3; color:#166534; border-radius:999px; padding:4px 9px; font-size:12px; font-weight:800; }
.cred {
  margin-top:10px; padding:10px 12px; border-radius:12px; background:#f8faf9; border:1px dashed var(--line);
  font:650 13px Manrope,sans-serif;
}
.cred code { font-family:ui-monospace,Consolas,monospace; font-weight:700; }
.flash { border-radius:14px; padding:12px 14px; font-weight:750; margin-bottom:14px; }
.err { background:#fef2f2; color:#991b1b; border:1px solid #fecaca; }
.ok { background:#ecfdf3; color:#166534; border:1px solid #bbf7d0; }
.empty { text-align:center; color:var(--muted); font-weight:700; padding:28px 16px; border:1px dashed var(--line); border-radius:14px; }
.badge { display:inline-flex; padding:4px 9px; border-radius:999px; font-size:11px; font-weight:800; }
.badge.on { background:#dcfce7; color:#166534; }
.badge.off { background:#fee2e2; color:#991b1b; }
@media (max-width:980px){ .grid,.row2 { grid-template-columns:1fr; } .hero,.head { flex-direction:column; align-items:flex-start; } }
</style>
</head>
<body>
<div class="wrap">
  <div class="hero">
    <div>
      <div class="kicker"><?= canada_partner_h($company) ?> · PartnerConnect</div>
      <h1>Partner Management</h1>
      <p>Store each partner’s name, full contract contacts, website, and login credentials in one place.</p>
    </div>
    <a class="btn btn-ghost" href="canada-partners.php">Open client monitor</a>
  </div>

  <?php if ($error !== ''): ?><p class="flash err"><?= canada_partner_h($error) ?></p><?php endif; ?>
  <?php if ($notice !== ''): ?><p class="flash ok"><?= canada_partner_h($notice) ?></p><?php endif; ?>

  <div class="grid">
    <section class="card">
      <div class="head">
        <div>
          <h2><?= $form['id'] > 0 ? 'Edit partner' : 'Add partner' ?></h2>
          <p class="sub">Capture the full partner profile used for contracts and follow-up.</p>
        </div>
        <span class="pill"><?= count($partners) ?> total</span>
      </div>

      <form method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
        <input type="hidden" name="commission_type" value="<?= canada_partner_h($form['commission_type'] ?: 'percent') ?>">
        <input type="hidden" name="commission_value" value="<?= canada_partner_h($form['commission_value'] ?: '25') ?>">

        <div class="field">
          <label for="name">Partner name</label>
          <input id="name" type="text" name="name" required maxlength="160" value="<?= canada_partner_h($form['name']) ?>" placeholder="e.g. Horizon Immigration Consulting">
        </div>
        <div class="field">
          <label for="service_name">Service / contract title</label>
          <input id="service_name" type="text" name="service_name" maxlength="160" value="<?= canada_partner_h($form['service_name']) ?>" placeholder="e.g. TCF Canada Training">
        </div>

        <div class="row2">
          <div class="field">
            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="<?= canada_partner_h($form['email']) ?>" placeholder="partner@example.com">
          </div>
          <div class="field">
            <label for="phone">Phone</label>
            <input id="phone" type="text" name="phone" value="<?= canada_partner_h($form['phone']) ?>" placeholder="+1 …">
          </div>
        </div>

        <div class="row2">
          <div class="field">
            <label for="location">Location</label>
            <input id="location" type="text" name="location" value="<?= canada_partner_h($form['location']) ?>" placeholder="City, province, country">
          </div>
          <div class="field">
            <label for="website">Website link</label>
            <input id="website" type="url" name="website" value="<?= canada_partner_h($form['website']) ?>" placeholder="https://…">
          </div>
        </div>

        <div class="row2">
          <div class="field">
            <label for="username">Username</label>
            <input id="username" type="text" name="username" value="<?= canada_partner_h($form['username']) ?>" placeholder="Portal / account username" autocomplete="off">
          </div>
          <div class="field">
            <label for="password">Password</label>
            <div class="pw-wrap">
              <input id="password" type="password" name="password" value="" placeholder="<?= $hasStoredPassword ? 'Leave blank to keep current' : 'Account password' ?>" autocomplete="new-password">
              <button type="button" class="pw-toggle" id="pwToggle">Show</button>
            </div>
            <?php if ($hasStoredPassword): ?>
              <p class="hint">A password is already saved. Enter a new one only if you want to replace it.</p>
            <?php endif; ?>
          </div>
        </div>

        <div class="field">
          <label for="contract_details">Full contract details</label>
          <textarea id="contract_details" name="contract_details" placeholder="Contract terms, parties, duration, commission notes, signing references…"><?= canada_partner_h($form['contract_details']) ?></textarea>
        </div>

        <div class="field">
          <label for="notes">Internal notes (optional)</label>
          <textarea id="notes" name="notes" placeholder="Staff-only notes"><?= canada_partner_h($form['notes']) ?></textarea>
        </div>

        <?php if ($form['id'] > 0): ?>
          <div class="field">
            <label for="active">Status</label>
            <select id="active" name="active">
              <option value="1" <?= $form['active'] === 1 ? 'selected' : '' ?>>Active</option>
              <option value="0" <?= $form['active'] !== 1 ? 'selected' : '' ?>>Inactive</option>
            </select>
          </div>
        <?php else: ?>
          <input type="hidden" name="active" value="1">
        <?php endif; ?>

        <div class="actions">
          <?php if ($form['id'] > 0): ?>
            <a class="btn btn-ghost" href="partner-management.php">Cancel edit</a>
          <?php endif; ?>
          <button class="primary" type="submit"><?= $form['id'] > 0 ? 'Save changes' : 'Save partner' ?></button>
        </div>
      </form>
    </section>

    <section class="card">
      <div class="head">
        <div>
          <h2>Partners</h2>
          <p class="sub">Search by name, email, phone, location, website, or username.</p>
        </div>
        <span class="pill"><?= count($list) ?> shown</span>
      </div>

      <form class="search-bar" method="get">
        <input type="search" name="q" value="<?= canada_partner_h($search) ?>" placeholder="Live filter partners…">
        <button class="ghost" type="submit">Search</button>
        <?php if ($search !== ''): ?>
          <a class="btn btn-ghost" href="partner-management.php">Clear</a>
        <?php endif; ?>
      </form>

      <?php if ($list === []): ?>
        <div class="empty">No partners match. Add one on the left.</div>
      <?php endif; ?>

      <?php foreach ($list as $partner): ?>
        <?php
          $isActive = (int) ($partner['active'] ?? 0) === 1;
          $loc = trim((string) (($partner['location'] ?? '') !== '' ? $partner['location'] : ($partner['city'] ?? '')));
          $site = trim((string) ($partner['website'] ?? ''));
          $user = trim((string) ($partner['username'] ?? ''));
          $pass = trim((string) ($partner['password_plain'] ?? ''));
        ?>
        <article class="partner">
          <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
            <div>
              <h3><?= canada_partner_h((string) $partner['name']) ?></h3>
              <div class="meta"><?= canada_partner_h((string) ($partner['service_name'] ?? '')) ?></div>
            </div>
            <span class="badge <?= $isActive ? 'on' : 'off' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span>
          </div>
          <div class="meta" style="margin-top:8px">
            <?= canada_partner_h((string) ($partner['email'] ?: 'No email')) ?>
            · <?= canada_partner_h((string) ($partner['phone'] ?: 'No phone')) ?>
          </div>
          <?php if ($loc !== ''): ?><div class="meta"><?= canada_partner_h($loc) ?></div><?php endif; ?>
          <?php if ($site !== ''): ?><div class="meta"><a href="<?= canada_partner_h($site) ?>" target="_blank" rel="noopener"><?= canada_partner_h($site) ?></a></div><?php endif; ?>
          <?php if ($user !== '' || $pass !== ''): ?>
            <div class="cred">
              Username: <code><?= canada_partner_h($user !== '' ? $user : '—') ?></code>
              · Password: <code class="pw-mask" data-pass="<?= canada_partner_h($pass) ?>"><?= $pass !== '' ? '••••••••' : '—' ?></code>
              <?php if ($pass !== ''): ?>
                <button type="button" class="ghost reveal-pass" style="padding:4px 8px;margin-left:6px;font-size:11px">Reveal</button>
              <?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if (trim((string) ($partner['contract_details'] ?? '')) !== ''): ?>
            <div class="chips"><span class="chip">Contract details saved</span></div>
          <?php endif; ?>
          <div class="actions" style="justify-content:flex-start;margin-top:10px">
            <a class="btn btn-ghost" href="?edit=<?= (int) $partner['id'] ?>">Edit</a>
            <a class="btn btn-ghost" href="canada-partners.php?partner=<?= (int) $partner['id'] ?>">Clients</a>
            <form method="post" onsubmit="return confirm('Delete this partner and linked client records?');">
              <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $partner['id'] ?>">
              <button class="danger" type="submit">Delete</button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  </div>
</div>
<script>
(() => {
  const toggle = document.getElementById('pwToggle');
  const input = document.getElementById('password');
  if (toggle && input) {
    toggle.addEventListener('click', () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      toggle.textContent = show ? 'Hide' : 'Show';
    });
  }
  document.querySelectorAll('.reveal-pass').forEach((btn) => {
    btn.addEventListener('click', () => {
      const code = btn.parentElement?.querySelector('.pw-mask');
      if (!code) return;
      const revealed = btn.dataset.open === '1';
      if (revealed) {
        code.textContent = '••••••••';
        btn.textContent = 'Reveal';
        btn.dataset.open = '0';
      } else {
        code.textContent = code.dataset.pass || '';
        btn.textContent = 'Hide';
        btn.dataset.open = '1';
      }
    });
  });
})();
</script>
</body>
</html>
