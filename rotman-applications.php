<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/rotman_review.php';

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}
$viewer = pcvc_application_report_viewer($conn);
if ($viewer['account_type'] !== 'personal'
    || !(pcvc_is_superadmin_role($viewer['role']) || pcvc_is_admission_manager_role($viewer['role']))) {
    http_response_code(403);
    exit('This page is for admissions reviewers.');
}

$_SESSION['rotman_review_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['rotman_review_token'];
$status = $_GET['status'] ?? 'all';
$statuses = ['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];
if (!is_string($status) || !isset($statuses[$status])) {
    $status = 'all';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['token'] ?? null;
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = $_POST['action'] ?? '';
    if (!is_string($postedToken) || !hash_equals($token, $postedToken)) {
        http_response_code(403);
        exit('Reload the page and try again.');
    }
    if (!$id || !in_array($action, ['approve', 'reject', 'retry'], true)) {
        http_response_code(400);
        exit('Invalid review action.');
    }
    session_write_close();
    $notice = rotman_review_application($conn, $id, $viewer['id'], $action, 'rotman_send_approved_application');
    session_start();
    $_SESSION['rotman_review_notice'] = $notice;
    header('Location: rotman-applications.php?status=' . $status, true, 303);
    exit;
}

if (isset($_GET['pdf'])) {
    $id = filter_var($_GET['pdf'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $application = $id ? rotman_application_by_id($conn, $id) : null;
    if ($application === null) {
        http_response_code(404);
        exit('Application not found.');
    }
    session_write_close();
    $pdf = rotman_application_pdf(json_decode($application['form_data'], true, 512, JSON_THROW_ON_ERROR));
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Rotman-' . $application['reference_id'] . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
}

$notice = $_SESSION['rotman_review_notice'] ?? '';
unset($_SESSION['rotman_review_notice']);
$number = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$offset = ($number - 1) * 50;
$stmt = $conn->prepare(
    "SELECT id, reference_id, given_name, surname, email, status, emailed_at, email_attempted_at, created_at
     FROM rotman_applications WHERE (? = 'all' OR status = ?) ORDER BY created_at DESC, id DESC LIMIT 51 OFFSET {$offset}"
);
$stmt->execute([$status, $status]);
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$hasNext = count($rows) > 50;
if ($hasNext) {
    array_pop($rows);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rotman Applications</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<?php $shareLink = rotman_public_form_url(); ?>
<main class="container py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="h4 mb-0">Rotman International Student Applications</h1>
        <a href="<?= rotman_html($shareLink) ?>" target="_blank" rel="noopener" class="btn btn-outline-dark">Open application form</a>
    </div>
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <label for="rotmanShareLink" class="form-label fw-semibold mb-1">Shareable application link</label>
            <p class="text-muted small mb-2">Copy this common link and send it to applicants. Same URL for everyone.</p>
            <div class="input-group">
                <input id="rotmanShareLink" type="text" class="form-control" readonly value="<?= rotman_html($shareLink) ?>">
                <button type="button" class="btn btn-dark" id="btnCopyRotmanLink">Copy link</button>
            </div>
            <div class="small text-success mt-2" id="rotmanCopyMsg" style="display:none">Link copied</div>
        </div>
    </div>
    <?php if ($notice !== ''): ?><p class="alert alert-info" role="status"><?= rotman_html($notice) ?></p><?php endif; ?>
    <nav class="btn-group mb-3 flex-wrap" aria-label="Filter by application status">
        <?php foreach ($statuses as $key => $label): ?>
        <a class="btn btn-outline-dark<?= $status === $key ? ' active' : '' ?>" href="?status=<?= $key ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="table-responsive">
        <table class="table table-striped align-middle">
            <thead><tr><th scope="col">Applicant</th><th scope="col">Submitted</th><th scope="col">Status</th><th scope="col">Application</th><th scope="col">Actions</th></tr></thead>
            <tbody>
            <?php if ($rows === []): ?><tr><td colspan="5">No applications found.</td></tr><?php endif; ?>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><strong><?= rotman_html($row['given_name'] . ' ' . $row['surname']) ?></strong><br>
                        <small><?= rotman_html($row['email']) ?><br><?= rotman_html($row['reference_id']) ?></small></td>
                    <td><?= rotman_html($row['created_at']) ?></td>
                    <td><?= $statuses[$row['status']] ?>
                        <?php if ($row['status'] === 'approved'): ?>
                            <br><small><?= $row['emailed_at'] !== null ? 'Email sent' : ($row['email_attempted_at'] !== null ? 'Email unconfirmed' : 'Email pending') ?></small>
                        <?php endif; ?>
                    </td>
                    <td><a href="?pdf=<?= (int) $row['id'] ?>" target="_blank" rel="noopener">View PDF</a></td>
                    <td>
                        <?php if ($row['status'] === 'pending' || ($row['status'] === 'approved' && $row['emailed_at'] === null)): ?>
                        <form method="post" action="?status=<?= $status ?>" class="d-flex flex-wrap gap-1">
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="token" value="<?= rotman_html($token) ?>">
                            <?php if ($row['status'] === 'pending'): ?>
                                <button class="btn btn-sm btn-success" name="action" value="approve">Approve &amp; email</button>
                                <button class="btn btn-sm btn-outline-danger" name="action" value="reject">Reject</button>
                            <?php else: ?>
                                <button class="btn btn-sm btn-outline-dark" name="action" value="retry">Retry email</button>
                            <?php endif; ?>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($number > 1): ?><a class="btn btn-outline-dark" href="?status=<?= $status ?>&amp;page=<?= $number - 1 ?>">Previous page</a><?php endif; ?>
    <?php if ($hasNext): ?><a class="btn btn-outline-dark" href="?status=<?= $status ?>&amp;page=<?= $number + 1 ?>">Next page</a><?php endif; ?>
</main>
<script>
(function () {
  const input = document.getElementById('rotmanShareLink');
  const btn = document.getElementById('btnCopyRotmanLink');
  const msg = document.getElementById('rotmanCopyMsg');
  if (!input || !btn) return;
  btn.addEventListener('click', async function () {
    const text = input.value || '';
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        await navigator.clipboard.writeText(text);
      } else {
        input.select();
        document.execCommand('copy');
      }
      if (msg) {
        msg.style.display = 'block';
        setTimeout(function () { msg.style.display = 'none'; }, 1600);
      }
    } catch (e) {
      input.select();
      alert('Copy the selected link manually.');
    }
  });
})();
</script>
</body>
</html>
