<?php
declare(strict_types=1);
/** @var string $dongseoProgram */
/** @var mysqli $conn */
/** @var array $viewer */
/** @var string $token */
/** @var string $status */
/** @var array $statuses */
/** @var string $notice */
/** @var list<array<string,mixed>> $rows */
/** @var bool $hasNext */
/** @var int $number */
/** @var list<string> $defaultRecipients */

$program = dongseo_program($dongseoProgram);
$toOptions = $program['to_options'];
$ccEmail = dongseo_approval_cc_email();
$shareLink = dongseo_public_form_url($dongseoProgram);
$adminScript = $program['admin'];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= dongseo_html($program['short']) ?> applications</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="h4 mb-0"><?= dongseo_html($program['title']) ?></h1>
    <a href="<?= dongseo_html($shareLink) ?>" target="_blank" rel="noopener" class="btn btn-outline-dark">Open application form</a>
  </div>

  <div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
      <label for="dongseoShareLink" class="form-label fw-semibold mb-1">Copy &amp; share application link</label>
      <div class="input-group">
        <input id="dongseoShareLink" type="text" class="form-control" readonly value="<?= dongseo_html($shareLink) ?>">
        <button type="button" class="btn btn-dark" id="btnCopyDongseoLink">Copy link</button>
      </div>
      <div class="small text-success mt-2" id="dongseoCopyMsg" style="display:none">Link copied</div>
    </div>
  </div>

  <div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
      <h2 class="h6 mb-2">Send approved PDF attachment to</h2>
      <p class="text-muted small mb-2">Choose which addresses receive the filled application PDF. CC is always included.</p>
      <form method="post" action="?status=<?= dongseo_html($status) ?>" class="row g-2 align-items-end">
        <input type="hidden" name="token" value="<?= dongseo_html($token) ?>">
        <input type="hidden" name="action" value="save_recipients">
        <?php foreach ($toOptions as $email => $label): ?>
        <div class="col-md-5">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="recipients[]" value="<?= dongseo_html($email) ?>" id="pref_<?= md5($email) ?>" <?= in_array($email, $defaultRecipients, true) ? 'checked' : '' ?>>
            <label class="form-check-label" for="pref_<?= md5($email) ?>"><?= dongseo_html($label) ?></label>
          </div>
        </div>
        <?php endforeach; ?>
        <div class="col-md-7">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" checked disabled id="pref_cc">
            <label class="form-check-label" for="pref_cc">CC: <?= dongseo_html($ccEmail) ?> (always)</label>
          </div>
        </div>
        <div class="col-12">
          <button type="submit" class="btn btn-sm btn-dark">Save email defaults</button>
        </div>
      </form>
    </div>
  </div>

  <?php if ($notice !== ''): ?><p class="alert alert-info" role="status"><?= dongseo_html($notice) ?></p><?php endif; ?>

  <nav class="btn-group mb-3 flex-wrap" aria-label="Filter by status">
    <?php foreach ($statuses as $key => $label): ?>
    <a class="btn btn-outline-dark<?= $status === $key ? ' active' : '' ?>" href="?status=<?= $key ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </nav>

  <div class="table-responsive">
    <table class="table table-striped align-middle">
      <thead><tr><th>Applicant</th><th>Submitted</th><th>Status</th><th>Application</th><th>Actions</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?><tr><td colspan="5">No applications found.</td></tr><?php endif; ?>
      <?php foreach ($rows as $row): ?>
        <tr>
          <td>
            <strong><?= dongseo_html($row['given_name'] . ' ' . $row['surname']) ?></strong><br>
            <small><?= dongseo_html($row['email']) ?><br><?= dongseo_html($row['reference_id']) ?></small>
          </td>
          <td><?= dongseo_html($row['created_at']) ?></td>
          <td><?= dongseo_html($statuses[$row['status']] ?? $row['status']) ?>
            <?php if ($row['status'] === 'approved'): ?>
              <br><small><?= $row['emailed_at'] !== null ? 'Email sent' : ($row['email_attempted_at'] !== null ? 'Email unconfirmed' : 'Email pending') ?></small>
            <?php endif; ?>
          </td>
          <td><a href="?pdf=<?= (int) $row['id'] ?>" target="_blank" rel="noopener">View PDF</a></td>
          <td>
            <?php if ($row['status'] === 'pending' || ($row['status'] === 'approved' && $row['emailed_at'] === null)): ?>
            <form method="post" action="?status=<?= dongseo_html($status) ?>" class="d-flex flex-column gap-1">
              <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
              <input type="hidden" name="token" value="<?= dongseo_html($token) ?>">
              <div class="small text-muted">Send PDF to:</div>
              <?php foreach ($toOptions as $email => $label): ?>
              <div class="form-check form-check-inline m-0">
                <input class="form-check-input" type="checkbox" name="recipients[]" value="<?= dongseo_html($email) ?>" id="r<?= (int) $row['id'] ?>_<?= md5($email) ?>" <?= in_array($email, $defaultRecipients, true) ? 'checked' : '' ?>>
                <label class="form-check-label small" for="r<?= (int) $row['id'] ?>_<?= md5($email) ?>"><?= dongseo_html($label) ?></label>
              </div>
              <?php endforeach; ?>
              <div class="small text-muted mb-1">CC: <?= dongseo_html($ccEmail) ?></div>
              <div class="d-flex flex-wrap gap-1">
                <?php if ($row['status'] === 'pending'): ?>
                <button class="btn btn-sm btn-success" name="action" value="approve">Approve &amp; email</button>
                <button class="btn btn-sm btn-outline-danger" name="action" value="reject">Reject</button>
                <?php else: ?>
                <button class="btn btn-sm btn-outline-dark" name="action" value="retry">Retry email</button>
                <?php endif; ?>
              </div>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($number > 1): ?><a class="btn btn-outline-dark" href="?status=<?= dongseo_html($status) ?>&amp;page=<?= $number - 1 ?>">Previous page</a><?php endif; ?>
  <?php if ($hasNext): ?><a class="btn btn-outline-dark" href="?status=<?= dongseo_html($status) ?>&amp;page=<?= $number + 1 ?>">Next page</a><?php endif; ?>
</main>
<script>
(function () {
  var input = document.getElementById('dongseoShareLink');
  var btn = document.getElementById('btnCopyDongseoLink');
  var msg = document.getElementById('dongseoCopyMsg');
  if (!btn || !input) return;
  btn.addEventListener('click', async function () {
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        await navigator.clipboard.writeText(input.value || '');
      } else {
        input.select();
        document.execCommand('copy');
      }
      if (msg) { msg.style.display = 'block'; setTimeout(function () { msg.style.display = 'none'; }, 1600); }
    } catch (e) {
      input.select();
      alert('Copy the selected link manually.');
    }
  });
})();
</script>
</body>
</html>
