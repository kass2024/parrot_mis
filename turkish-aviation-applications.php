<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/turkish_aviation_schema.php';
require_once __DIR__ . '/helpers/secure_file.php';

tav_ensure_schema($conn);

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
if ($adminId <= 0) {
    header('Location: admin-login.php');
    exit;
}

$notice = '';
$error = '';
$statusLabels = tav_status_labels();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $appId = (int) ($_POST['application_id'] ?? 0);
    $status = (string) ($_POST['status'] ?? '');
    $counsellor = trim((string) ($_POST['counsellor'] ?? ''));
    $confirmedCourse = trim((string) ($_POST['confirmed_course'] ?? ''));
    $confirmedIntake = trim((string) ($_POST['confirmed_intake'] ?? ''));
    $note = trim((string) ($_POST['admin_notes'] ?? ''));
    if ($appId > 0 && isset($statusLabels[$status])) {
        $stmt = $conn->prepare(
            'UPDATE turkish_aviation_applications
             SET status = ?, counsellor = ?, confirmed_course = ?, confirmed_intake = ?, admin_notes = ?
             WHERE id = ?'
        );
        if ($stmt) {
            $stmt->bind_param('sssssi', $status, $counsellor, $confirmedCourse, $confirmedIntake, $note, $appId);
            $stmt->execute();
            $stmt->close();
            $notice = 'Application updated.';
        } else {
            $error = 'Could not update that application.';
        }
    } else {
        $error = 'Could not update that application.';
    }
}

$statusFilter = (string) ($_GET['status'] ?? 'all');
if ($statusFilter !== 'all' && !isset($statusLabels[$statusFilter])) {
    $statusFilter = 'all';
}
$search = trim((string) ($_GET['q'] ?? ''));
$where = ['1=1'];
$params = [];
$types = '';
if ($statusFilter !== 'all') {
    $where[] = 'status = ?';
    $params[] = $statusFilter;
    $types .= 's';
}
if ($search !== '') {
    $where[] = '(full_name LIKE ? OR email LIKE ? OR reference_id LIKE ? OR phone LIKE ? OR programme LIKE ? OR nationality LIKE ? OR a01e714_number LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
    $types .= 'sssssss';
}
$sql = 'SELECT * FROM turkish_aviation_applications WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT 300';
$stmt = $conn->prepare($sql);
if ($stmt && $params) {
    $stmt->bind_param($types, ...$params);
}
$rows = [];
if ($stmt) {
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

$months = tav_intake_months();

function tav_doc_link(string $path, string $label): string
{
    if (trim($path) === '') {
        return '—';
    }
    $rel = function_exists('pcvc_norm_upload_rel_path') ? pcvc_norm_upload_rel_path($path) : $path;
    if ($rel === '') {
        return '—';
    }
    $url = function_exists('pcvc_secure_file_url') ? pcvc_secure_file_url($rel) : $rel;

    return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Turkish Aviation Training — applications</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body { background:#f3f6f4; font-family:system-ui,sans-serif; color:#122018; }
.wrap { max-width:1280px; margin:0 auto; padding:1.2rem; }
.page-head { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:.75rem; margin-bottom:1rem; }
.page-head h1 { margin:0; font-size:1.25rem; color:#1b4332; }
.page-head p { margin:.2rem 0 0; color:#5c6b63; }
.badge-received { background:#eef6f1; color:#1b4332; }
.badge-under_review { background:#dbeafe; color:#1e40af; }
.badge-submitted { background:#fef3c7; color:#92400e; }
.badge-offer_received { background:#d1fae5; color:#065f46; }
.badge-rejected { background:#fee2e2; color:#991b1b; }
.table td { vertical-align:top; }
.detail { font-size:.82rem; color:#5c6b63; }
.docs a { white-space:nowrap; }
</style>
</head>
<body>
<div class="wrap">
  <div class="page-head">
    <div>
      <h1>Turkish Aviation Training by UK Company</h1>
      <p>Admission records only · Türkiye · Passport, academic, CV and A01E714 documents</p>
    </div>
    <div class="d-flex gap-2">
      <a class="btn btn-outline-success" href="turkish-aviation-share-link.php">Issue private link</a>
      <a class="btn btn-success" href="turkish-aviation-application.php?staff=1">Add student</a>
    </div>
  </div>

  <?php if ($notice !== ''): ?><div class="alert alert-success"><?= tav_h($notice) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="alert alert-danger"><?= tav_h($error) ?></div><?php endif; ?>

  <form class="row g-2 mb-3" method="get">
    <div class="col-md-3">
      <select class="form-select" name="status">
        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
        <?php foreach ($statusLabels as $key => $label): ?>
          <option value="<?= tav_h($key) ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= tav_h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-6">
      <input class="form-control" name="q" value="<?= tav_h($search) ?>" placeholder="Name, email, reference, phone, programme, nationality">
    </div>
    <div class="col-md-2"><button class="btn btn-outline-success w-100">Filter</button></div>
  </form>

  <div class="table-responsive bg-white border rounded">
    <table class="table table-sm align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Applicant</th>
          <th>Programme / intake</th>
          <th>Documents</th>
          <th>Status</th>
          <th style="min-width:280px">Update</th>
        </tr>
      </thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="5" class="text-center text-muted py-4">No Turkish Aviation applications yet.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $row): ?>
        <?php
          $monthNum = (int) ($row['intake_month'] ?? 0);
          $intakeLabel = ($months[$monthNum] ?? '') . ' ' . ((int) ($row['intake_year'] ?? 0) ?: '');
          $intakeLabel = trim($intakeLabel) !== '' ? trim($intakeLabel) : '—';
        ?>
        <tr>
          <td>
            <strong><?= tav_h((string) $row['full_name']) ?></strong><br>
            <span class="detail">
              <?= tav_h((string) $row['reference_id']) ?> · <?= tav_h((string) $row['email']) ?><br>
              <?= tav_h((string) $row['phone']) ?>
              <?php if ((string) $row['nationality'] !== ''): ?> · <?= tav_h((string) $row['nationality']) ?><?php endif; ?>
            </span>
          </td>
          <td>
            <div><?= tav_h(tav_programme_label((string) $row['programme'])) ?></div>
            <div class="detail">
              <?php if ((string) ($row['alternative_programme'] ?? '') !== ''): ?>
                Alt: <?= tav_h((string) $row['alternative_programme']) ?><br>
              <?php endif; ?>
              Intake: <?= tav_h($intakeLabel) ?>
              <?php if ((string) ($row['preferred_start_date'] ?? '') !== ''): ?> · Start: <?= tav_h((string) $row['preferred_start_date']) ?><?php endif; ?>
              <br>A01E714: <?= tav_h((string) ($row['a01e714_status'] ?? '') !== '' ? (string) $row['a01e714_status'] : '—') ?>
              <br>Accommodation: <?= tav_h((string) $row['accommodation'] === 'requested' ? 'Requested' : ((string) $row['accommodation'] === 'own' ? 'Own' : '—')) ?>
            </div>
          </td>
          <td class="small docs">
            <?= tav_doc_link((string) $row['passport_file'], 'Passport') ?>
            · <?= tav_doc_link((string) $row['academic_file'], 'Academic') ?>
            · <?= tav_doc_link((string) $row['cv_file'], 'CV') ?>
            · <?= tav_doc_link((string) $row['a01e714_file'], 'A01E714') ?>
          </td>
          <td>
            <span class="badge badge-<?= tav_h((string) $row['status']) ?>">
              <?= tav_h($statusLabels[(string) $row['status']] ?? (string) $row['status']) ?>
            </span>
          </td>
          <td>
            <form method="post" class="vstack gap-1">
              <input type="hidden" name="application_id" value="<?= (int) $row['id'] ?>">
              <select name="status" class="form-select form-select-sm">
                <?php foreach ($statusLabels as $key => $label): ?>
                  <option value="<?= tav_h($key) ?>" <?= (string) $row['status'] === $key ? 'selected' : '' ?>><?= tav_h($label) ?></option>
                <?php endforeach; ?>
              </select>
              <input class="form-control form-control-sm" name="counsellor" value="<?= tav_h((string) ($row['counsellor'] ?? '')) ?>" placeholder="Counsellor">
              <input class="form-control form-control-sm" name="confirmed_course" value="<?= tav_h((string) ($row['confirmed_course'] ?? '')) ?>" placeholder="Confirmed course">
              <input class="form-control form-control-sm" name="confirmed_intake" value="<?= tav_h((string) ($row['confirmed_intake'] ?? '')) ?>" placeholder="Confirmed intake">
              <textarea class="form-control form-control-sm" name="admin_notes" rows="2" placeholder="Notes"><?= tav_h((string) ($row['admin_notes'] ?? '')) ?></textarea>
              <button class="btn btn-sm btn-outline-success">Save</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
</body>
</html>