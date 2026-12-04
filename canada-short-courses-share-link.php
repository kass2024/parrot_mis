<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/canada_short_courses_schema.php';

csc_ensure_schema($conn);

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
if ($adminId <= 0) {
    header('Location: admin-login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';
$createdUrl = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (empty($_POST['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], (string) $_POST['csrf_token'])) {
        $error = 'Session expired. Refresh and try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        if ($action === 'create') {
            $label = trim((string) ($_POST['label'] ?? ''));
            $result = csc_create_invite_token($conn, $adminId, $label);
            if (!empty($result['ok'])) {
                $createdUrl = (string) ($result['url'] ?? '');
                $message = 'Private one-time link created. Share it with one student only.';
            } else {
                $error = (string) ($result['error'] ?? 'Could not create link.');
            }
        } elseif ($action === 'revoke') {
            $inviteId = (int) ($_POST['invite_id'] ?? 0);
            if (csc_revoke_invite_token($conn, $inviteId)) {
                $message = 'Invite link revoked.';
            } else {
                $error = 'Could not revoke that link (it may already be used).';
            }
        }
    }
}

$rows = [];
$res = $conn->query(
    'SELECT id, token, label, created_by_admin_id, created_at, opened_at, used_at, revoked_at, application_reference
     FROM canada_short_courses_invite_tokens
     ORDER BY id DESC
     LIMIT 80'
);
if ($res) {
    $rows = $res->fetch_all(MYSQLI_ASSOC);
    $res->free();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Short Courses private links</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body { background:#f3f6f4; font-family:system-ui,sans-serif; color:#122018; }
.wrap { max-width:980px; margin:0 auto; padding:1.2rem; }
.card-soft { background:#fff; border:1px solid #e4ebe6; border-radius:14px; padding:1.1rem 1.2rem; box-shadow:0 8px 22px rgba(18,32,24,.05); }
h1 { font-size:1.25rem; color:#1b4332; margin:0; }
.muted { color:#5c6b63; }
.badge-open { background:#eef6f1; color:#1b4332; }
.badge-used { background:#d1fae5; color:#065f46; }
.badge-revoked { background:#fee2e2; color:#991b1b; }
.url-box { font-family:ui-monospace,Consolas,monospace; font-size:.84rem; word-break:break-all; }
</style>
</head>
<body>
<div class="wrap">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1>Canada Short Courses — private one-time links</h1>
      <p class="muted mb-0">Create a unique link for each student. After one submission, the link closes.</p>
    </div>
    <a class="btn btn-outline-success" href="canada-short-courses-applications.php">View applications</a>
  </div>

  <?php if ($message !== ''): ?><div class="alert alert-success"><?= csc_h($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="alert alert-danger"><?= csc_h($error) ?></div><?php endif; ?>

  <div class="card-soft mb-3">
    <h2 class="h5 mb-2">Create private link</h2>
    <form method="post" class="row g-2 align-items-end">
      <input type="hidden" name="csrf_token" value="<?= csc_h((string) $_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="create">
      <div class="col-md-8">
        <label class="form-label" for="label">Optional note (student / counsellor)</label>
        <input class="form-control" id="label" name="label" maxlength="160" placeholder="e.g. Jean Baptiste – counsellor Aline">
      </div>
      <div class="col-md-4">
        <button class="btn btn-success w-100" type="submit">Generate one-time link</button>
      </div>
    </form>
    <?php if ($createdUrl !== ''): ?>
      <div class="mt-3">
        <label class="form-label">Share this link with one student only</label>
        <div class="input-group">
          <input class="form-control url-box" id="createdUrl" readonly value="<?= csc_h($createdUrl) ?>">
          <button type="button" class="btn btn-dark" id="copyCreated">Copy</button>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div class="card-soft">
    <h2 class="h5 mb-3">Recent invite links</h2>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0">
        <thead>
          <tr>
            <th>Created</th>
            <th>Note</th>
            <th>Status</th>
            <th>Link</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php if ($rows === []): ?>
          <tr><td colspan="5" class="text-center text-muted py-4">No invite links yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $row): ?>
          <?php
            $token = (string) $row['token'];
            $url = csc_invite_public_url($token);
            if (!empty($row['revoked_at'])) {
                $status = 'revoked';
                $statusLabel = 'Revoked';
            } elseif (!empty($row['used_at'])) {
                $status = 'used';
                $statusLabel = 'Used' . ((string) $row['application_reference'] !== '' ? ' · ' . (string) $row['application_reference'] : '');
            } else {
                $status = 'open';
                $statusLabel = !empty($row['opened_at']) ? 'Open (opened)' : 'Open';
            }
          ?>
          <tr>
            <td class="small"><?= csc_h((string) $row['created_at']) ?></td>
            <td><?= csc_h((string) ($row['label'] !== '' ? $row['label'] : '—')) ?></td>
            <td><span class="badge badge-<?= csc_h($status) ?>"><?= csc_h($statusLabel) ?></span></td>
            <td class="small">
              <?php if ($status === 'open'): ?>
                <div class="input-group input-group-sm">
                  <input class="form-control url-box" readonly value="<?= csc_h($url) ?>">
                  <button type="button" class="btn btn-outline-secondary copy-link" data-url="<?= csc_h($url) ?>">Copy</button>
                </div>
              <?php else: ?>
                <span class="muted">Closed</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($status === 'open'): ?>
                <form method="post" onsubmit="return confirm('Revoke this private link?');">
                  <input type="hidden" name="csrf_token" value="<?= csc_h((string) $_SESSION['csrf_token']) ?>">
                  <input type="hidden" name="action" value="revoke">
                  <input type="hidden" name="invite_id" value="<?= (int) $row['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger">Revoke</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<script>
async function copyText(value, btn) {
  try {
    await navigator.clipboard.writeText(value);
  } catch (e) {
    const tmp = document.createElement('textarea');
    tmp.value = value;
    document.body.appendChild(tmp);
    tmp.select();
    document.execCommand('copy');
    document.body.removeChild(tmp);
  }
  if (btn) {
    const old = btn.textContent;
    btn.textContent = 'Copied';
    setTimeout(() => { btn.textContent = old; }, 1400);
  }
}
document.getElementById('copyCreated')?.addEventListener('click', function () {
  copyText(document.getElementById('createdUrl').value, this);
});
document.querySelectorAll('.copy-link').forEach((btn) => {
  btn.addEventListener('click', function () {
    copyText(this.getAttribute('data-url') || '', this);
  });
});
</script>
</body>
</html>
