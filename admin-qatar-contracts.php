<?php
declare(strict_types=1);

session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/qatar_work_contract.php';

if (!isset($_SESSION['admin_id'])) {
    http_response_code(403);
    exit('Unauthorized access');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

qatar_work_contract_ensure_schema($conn);
$result = $conn->query(
    "SELECT id, contract_token, reference_number, language, status, client_name, email, phone, sent_at, created_at, signed_at
     FROM qatar_work_contracts
     WHERE status = 'signed'
     ORDER BY id DESC"
);
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$base = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'mis.visaconsultantcanada.com')
    . rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/\\');
$showSent = isset($_GET['sent']) && $_GET['sent'] == '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Signed Qatar work contracts</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { margin: 0; padding: 28px 16px; background: #eef5ec; font-family: "Segoe UI", sans-serif; color: #1c1917; }
.wrap { max-width: 1100px; margin: 0 auto; background: #fff; border-radius: 14px; padding: 22px; box-shadow: 0 12px 32px rgba(28,25,23,.08); }
h1 { margin: 0 0 14px; font-size: 22px; color: #2f5d28; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e5efe2; font-size: 14px; vertical-align: top; }
th { font-size: 12px; text-transform: uppercase; color: #2f5d28; }
a.btn, button.btn { display: inline-block; margin: 0 6px 6px 0; background: #2f5d28; color: #fff; text-decoration: none; border-radius: 6px; padding: 6px 10px; font-weight: 700; font-size: 13px; border: 0; cursor: pointer; }
.btn-send { background: #17a2b8; }
.btn-resend { background: #fd7e14; }
.btn:disabled { opacity: 0.65; cursor: not-allowed; }
.empty { color: #78716c; padding: 28px 0; }
.ok { background: #d4edda; color: #155724; padding: 10px 12px; border-radius: 8px; margin-bottom: 12px; }
.small { color: #6c757d; font-size: 12px; }
</style>
</head>
<body>
<div class="wrap">
  <h1>Signed Qatar work contracts</h1>
  <?php if ($showSent): ?><div class="ok">Email sent successfully.</div><?php endif; ?>
  <table>
    <thead><tr><th>Reference</th><th>Lang</th><th>Client</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$result || $result->num_rows === 0): ?>
      <tr><td colspan="5" class="empty">No signed Qatar contracts yet. They appear here after the client signs.</td></tr>
    <?php endif; ?>
    <?php if ($result): while ($row = $result->fetch_assoc()): ?>
      <?php
        $isFrench = qatar_work_contract_lang($row) === 'french';
        $url = $base . '/' . ($isFrench ? 'qatar-work-contract-french.php' : 'qatar-work-contract.php')
            . '?token=' . rawurlencode((string) $row['contract_token']);
        $hasBeenSent = !empty($row['sent_at']);
      ?>
      <tr>
        <td><?= htmlspecialchars((string) ($row['reference_number'] ?: '—'), ENT_QUOTES, 'UTF-8') ?><br><span class="small"><?= htmlspecialchars((string) ($row['signed_at'] ?? $row['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
        <td><?= $isFrench ? 'FR' : 'EN' ?></td>
        <td><?= htmlspecialchars((string) ($row['client_name'] ?: '—'), ENT_QUOTES, 'UTF-8') ?><br><?= htmlspecialchars((string) ($row['email'] ?: ''), ENT_QUOTES, 'UTF-8') ?></td>
        <td>signed<?php if ($hasBeenSent): ?><br><span class="small">Sent <?= htmlspecialchars(date('M j', strtotime((string) $row['sent_at']))) ?></span><?php endif; ?></td>
        <td>
          <a class="btn" href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">Open</a>
          <a class="btn" href="admin-download-qatar-contract.php?id=<?= (int) $row['id'] ?>">PDF</a>
          <form class="send-form" method="post" action="admin-send-qatar-contract.php" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="contract_id" value="<?= (int) $row['id'] ?>">
            <button class="btn <?= $hasBeenSent ? 'btn-resend' : 'btn-send' ?>" type="button" onclick="sendQatar(this)" title="<?= $hasBeenSent ? 'Resend signed PDF' : 'Email signed PDF' ?>">
              <?= $hasBeenSent ? 'Resend' : 'Email' ?>
            </button>
          </form>
        </td>
      </tr>
    <?php endwhile; endif; ?>
    </tbody>
  </table>
</div>
<script>
function sendQatar(btn) {
  const form = btn.closest('form');
  const orig = btn.innerHTML;
  btn.disabled = true;
  btn.textContent = 'Sending...';
  fetch(form.action, { method: 'POST', body: new FormData(form) })
    .then(r => r.json())
    .then(data => {
      if (data.success) {
        window.location.href = 'admin-qatar-contracts.php?sent=1';
      } else {
        alert(data.error || 'Failed to send email.');
        btn.disabled = false;
        btn.innerHTML = orig;
      }
    })
    .catch(() => {
      alert('Network error.');
      btn.disabled = false;
      btn.innerHTML = orig;
    });
}
</script>
</body>
</html>
