<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/eci_malta_schema.php';
require_once __DIR__ . '/helpers/secure_file.php';

eci_ensure_schema($conn);

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
if ($adminId <= 0) {
    header('Location: admin-login.php');
    exit;
}

$notice = '';
$error = '';
$defaultRecipients = eci_load_recipient_prefs();
$toOptions = eci_approval_to_options();
$ccEmail = eci_approval_cc_email();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? 'update_status');

    if ($action === 'save_recipients') {
        $picked = eci_normalize_approval_recipients($_POST['recipients'] ?? []);
        eci_save_recipient_prefs($picked);
        $defaultRecipients = $picked;
        $notice = 'Approval email recipients saved. CC stays ' . $ccEmail . '.';
    } else {
        $appId = (int) ($_POST['application_id'] ?? 0);
        $status = (string) ($_POST['status'] ?? '');
        $allowed = ['pending', 'under_review', 'approved', 'rejected'];
        $recipients = eci_normalize_approval_recipients($_POST['recipients'] ?? $defaultRecipients);

        if ($appId <= 0) {
            $error = 'Could not update that application.';
        } else {
            $fetch = $conn->prepare('SELECT * FROM eci_malta_applications WHERE id = ? LIMIT 1');
            $app = null;
            if ($fetch) {
                $fetch->bind_param('i', $appId);
                $fetch->execute();
                $app = $fetch->get_result()->fetch_assoc();
                $fetch->close();
            }
            if (!is_array($app)) {
                $error = 'Application not found.';
            } elseif ($action === 'resend_email') {
                if ((string) ($app['status'] ?? '') !== 'approved') {
                    $error = 'Only approved applications can be emailed.';
                } else {
                    $conn->query('UPDATE eci_malta_applications SET email_attempted_at = NOW() WHERE id = ' . $appId);
                    $result = eci_send_approved_application($app, $recipients);
                    if (!empty($result['ok'])) {
                        $conn->query('UPDATE eci_malta_applications SET emailed_at = NOW() WHERE id = ' . $appId);
                        $notice = 'Approval email resent to ' . implode(', ', $result['recipients'] ?? $recipients) . ' (CC: ' . $ccEmail . ').';
                    } else {
                        $error = 'Email failed: ' . (string) ($result['error'] ?? 'unknown error');
                    }
                }
            } elseif (in_array($status, $allowed, true)) {
                $note = trim((string) ($_POST['admin_notes'] ?? ''));
                $stmt = $conn->prepare('UPDATE eci_malta_applications SET status = ?, admin_notes = ? WHERE id = ?');
                if (!$stmt) {
                    $error = 'Could not update that application.';
                } else {
                    $stmt->bind_param('ssi', $status, $note, $appId);
                    $stmt->execute();
                    $stmt->close();
                    $notice = 'Application updated.';

                    if ($status === 'approved') {
                        $app['status'] = 'approved';
                        $conn->query('UPDATE eci_malta_applications SET email_attempted_at = NOW() WHERE id = ' . $appId);
                        $result = eci_send_approved_application($app, $recipients);
                        if (!empty($result['ok'])) {
                            $conn->query('UPDATE eci_malta_applications SET emailed_at = NOW() WHERE id = ' . $appId);
                            $notice = 'Approved and emailed to ' . implode(', ', $result['recipients'] ?? $recipients) . ' (CC: ' . $ccEmail . ').';
                        } else {
                            $notice = 'Approved, but email failed: ' . (string) ($result['error'] ?? 'unknown error') . ' Use Resend email.';
                        }
                    }
                }
            } else {
                $error = 'Could not update that application.';
            }
        }
    }
}

$statusFilter = (string) ($_GET['status'] ?? 'all');
$allowedFilters = ['all', 'pending', 'under_review', 'approved', 'rejected'];
if (!in_array($statusFilter, $allowedFilters, true)) {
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
    $where[] = '(first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR reference_id LIKE ? OR course_title LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
    $types .= 'sssss';
}
$sql = 'SELECT * FROM eci_malta_applications WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT 300';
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

if (isset($_GET['export']) && (string) $_GET['export'] === 'pdf') {
    require_once __DIR__ . '/vendor/autoload.php';
    $htmlRows = '';
    $n = 0;
    foreach ($rows as $row) {
        $n++;
        $fullName = trim(preg_replace(
            '/\s+/',
            ' ',
            trim((string) ($row['title'] ?? '') . ' ' . (string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''))
        ) ?? '');
        if ($fullName === '') {
            $fullName = 'Student';
        }
        $email = trim((string) ($row['email'] ?? ''));
        $phone = trim((string) ($row['phone'] ?? ''));
        $contacts = trim($email . ($email !== '' && $phone !== '' ? ' · ' : '') . $phone);
        if ($contacts === '') {
            $contacts = '—';
        }
        $htmlRows .= '<tr>'
            . '<td class="num">' . $n . '</td>'
            . '<td>' . htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . htmlspecialchars($contacts, ENT_QUOTES, 'UTF-8') . '</td>'
            . '</tr>';
    }
    if ($htmlRows === '') {
        $htmlRows = '<tr><td colspan="3" style="text-align:center;color:#64748b;padding:18px">No applications in this view.</td></tr>';
    }
    $filterLabel = $statusFilter === 'all' ? 'All statuses' : str_replace('_', ' ', $statusFilter);
    if ($search !== '') {
        $filterLabel .= ' · search: ' . $search;
    }
    $generated = date('Y-m-d H:i');
    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
      body{font-family:DejaVu Sans,sans-serif;color:#0f172a;font-size:12px}
      h1{font-size:18px;margin:0 0 4px;color:#14532d}
      .meta{color:#64748b;margin:0 0 14px;font-size:11px}
      table{width:100%;border-collapse:collapse}
      th,td{border:1px solid #d7e7dc;padding:8px 10px;vertical-align:top;text-align:left}
      th{background:#f0fdf4;color:#14532d;font-size:11px;text-transform:uppercase;letter-spacing:.03em}
      td.num{width:36px;color:#64748b;text-align:center}
    </style></head><body>
      <h1>ECI Malta — Names &amp; contacts</h1>
      <p class="meta">European College of Innovation · ' . htmlspecialchars($filterLabel, ENT_QUOTES, 'UTF-8')
        . ' · ' . (int) count($rows) . ' student(s) · Generated ' . htmlspecialchars($generated, ENT_QUOTES, 'UTF-8') . '</p>
      <table>
        <thead><tr><th>#</th><th>Full name</th><th>Contacts</th></tr></thead>
        <tbody>' . $htmlRows . '</tbody>
      </table>
    </body></html>';

    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $file = 'eci-malta-contacts-' . date('Ymd-His') . '.pdf';
    $dompdf->stream($file, ['Attachment' => true]);
    exit;
}

$kpi = [
    'total' => 0,
    'pending' => 0,
    'under_review' => 0,
    'approved' => 0,
    'rejected' => 0,
];
$kpiRes = $conn->query(
    "SELECT
        COUNT(*) AS total,
        SUM(LOWER(TRIM(COALESCE(status,''))) = 'pending') AS pending,
        SUM(LOWER(TRIM(COALESCE(status,''))) = 'under_review') AS under_review,
        SUM(LOWER(TRIM(COALESCE(status,''))) = 'approved') AS approved,
        SUM(LOWER(TRIM(COALESCE(status,''))) = 'rejected') AS rejected
     FROM eci_malta_applications"
);
if ($kpiRes && ($kpiRow = $kpiRes->fetch_assoc())) {
    foreach ($kpi as $k => $_) {
        $kpi[$k] = (int) ($kpiRow[$k] ?? 0);
    }
    $kpiRes->free();
}
$approvedRate = $kpi['total'] > 0
    ? (int) round(($kpi['approved'] / $kpi['total']) * 100)
    : 0;

function eci_doc_link(string $path, string $label): string
{
    $rel = function_exists('pcvc_norm_upload_rel_path') ? pcvc_norm_upload_rel_path($path) : $path;
    if ($rel === '') {
        return '';
    }
    $url = function_exists('pcvc_secure_file_url') ? pcvc_secure_file_url($rel) : $rel;
    return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
}

function eci_cell(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function eci_kpi_href(string $status, string $search): string
{
    $q = ['status' => $status];
    if ($search !== '') {
        $q['q'] = $search;
    }
    return 'eci-malta-applications.php?' . http_build_query($q);
}

function eci_export_pdf_href(string $status, string $search): string
{
    $q = ['export' => 'pdf', 'status' => $status];
    if ($search !== '') {
        $q['q'] = $search;
    }
    return 'eci-malta-applications.php?' . http_build_query($q);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ECI Malta applications</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
:root {
  --ink:#0f172a; --muted:#64748b; --line:#d7e7dc; --deep:#14532d; --sky:#0284c7;
}
body { background:linear-gradient(180deg,#eef8f1,#f8fafc 40%,#fff); color:var(--ink); font-family:"Segoe UI",system-ui,sans-serif; }
.wrap { max-width:1280px; margin:0 auto; padding:1.2rem; }
.hero {
  background:linear-gradient(135deg,#14532d,#15803d 55%,#0284c7);
  color:#fff; border-radius:18px; padding:18px 18px 16px; margin-bottom:14px;
  box-shadow:0 14px 30px rgba(20,83,45,.16);
  display:flex; flex-wrap:wrap; justify-content:space-between; gap:12px; align-items:center;
}
.hero h1 { margin:0; font-size:clamp(1.15rem,2.4vw,1.45rem); font-weight:800; }
.hero p { margin:4px 0 0; opacity:.92; font-size:.92rem; }
.hero-actions { display:flex; flex-wrap:wrap; gap:8px; }
.hero .btn { border:0; font-weight:750; border-radius:12px; text-decoration:none; display:inline-flex; align-items:center; padding:10px 14px; }
.hero .btn-light { background:#fff; color:#14532d; }
.hero .btn-pdf { background:#0f172a; color:#fff; }
.kpi-grid { display:grid; grid-template-columns:repeat(6,minmax(0,1fr)); gap:10px; margin-bottom:14px; }
@media (max-width:1100px){ .kpi-grid { grid-template-columns:repeat(3,minmax(0,1fr)); } }
@media (max-width:640px){ .kpi-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
.kpi {
  display:block; text-decoration:none; color:inherit; background:#fff; border:1px solid var(--line);
  border-radius:16px; padding:14px 14px 12px; box-shadow:0 8px 20px rgba(15,23,42,.04);
  transition:transform .15s ease, box-shadow .15s ease, border-color .15s ease;
}
.kpi:hover { transform:translateY(-2px); box-shadow:0 12px 24px rgba(15,23,42,.08); border-color:#86efac; }
.kpi.is-active { border-color:#14532d; box-shadow:0 0 0 2px rgba(20,83,45,.18); }
.kpi .n { font-size:1.65rem; font-weight:800; line-height:1; color:var(--deep); }
.kpi .l { margin-top:6px; font-size:.78rem; font-weight:750; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; }
.kpi.pending .n { color:#b45309; }
.kpi.review .n { color:#1d4ed8; }
.kpi.approved .n { color:#047857; }
.kpi.rejected .n { color:#b91c1c; }
.kpi.rate .n { color:#0369a1; }
.badge-pending { background:#fef3c7; color:#92400e; }
.badge-under_review { background:#dbeafe; color:#1e40af; }
.badge-approved { background:#d1fae5; color:#065f46; }
.badge-rejected { background:#fee2e2; color:#991b1b; }
.panel { background:#fff; border:1px solid var(--line); border-radius:16px; overflow:hidden; box-shadow:0 8px 20px rgba(15,23,42,.04); }
.filters { background:#fff; border:1px solid var(--line); border-radius:16px; padding:12px; margin-bottom:12px; }
.table-meta { color:var(--muted); font-size:.84rem; margin:0 0 8px; font-weight:650; }
details summary { cursor:pointer; }
</style>
</head>
<body>
<div class="wrap">
  <div class="hero">
    <div>
      <h1>Malta — ECI student application</h1>
      <p>European College of Innovation — live application pipeline.</p>
    </div>
    <div class="hero-actions">
      <a class="btn btn-pdf" href="<?= eci_cell(eci_export_pdf_href($statusFilter, $search)) ?>">PDF export — names &amp; contacts</a>
      <a class="btn btn-light" href="eci-malta-application.php?staff=1">Add student</a>
    </div>
  </div>

  <?php if ($notice !== ''): ?><p class="alert alert-success" role="status"><?= eci_cell($notice) ?></p><?php endif; ?>
  <?php if ($error !== ''): ?><p class="alert alert-danger" role="alert"><?= eci_cell($error) ?></p><?php endif; ?>

  <div class="panel p-3 mb-3">
    <h2 class="h6 mb-2">Send approved application to</h2>
    <p class="text-muted small mb-2">Tick which addresses receive the approved package (form + documents). CC is always included.</p>
    <form method="post" class="row g-2 align-items-end">
      <input type="hidden" name="action" value="save_recipients">
      <?php foreach ($toOptions as $email => $label): ?>
      <div class="col-md-4">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="recipients[]" value="<?= eci_cell($email) ?>" id="pref_<?= md5($email) ?>" <?= in_array($email, $defaultRecipients, true) ? 'checked' : '' ?>>
          <label class="form-check-label" for="pref_<?= md5($email) ?>"><?= eci_cell($label) ?></label>
        </div>
      </div>
      <?php endforeach; ?>
      <div class="col-md-8">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" checked disabled id="pref_cc">
          <label class="form-check-label" for="pref_cc">CC: <?= eci_cell($ccEmail) ?> (always)</label>
        </div>
      </div>
      <div class="col-12">
        <button type="submit" class="btn btn-sm btn-dark">Save email defaults</button>
      </div>
    </form>
  </div>

  <div class="kpi-grid" aria-label="ECI Malta application KPIs">
    <a class="kpi<?= $statusFilter === 'all' ? ' is-active' : '' ?>" href="<?= eci_cell(eci_kpi_href('all', $search)) ?>">
      <div class="n"><?= (int) $kpi['total'] ?></div>
      <div class="l">All applications</div>
    </a>
    <a class="kpi pending<?= $statusFilter === 'pending' ? ' is-active' : '' ?>" href="<?= eci_cell(eci_kpi_href('pending', $search)) ?>">
      <div class="n"><?= (int) $kpi['pending'] ?></div>
      <div class="l">Pending</div>
    </a>
    <a class="kpi review<?= $statusFilter === 'under_review' ? ' is-active' : '' ?>" href="<?= eci_cell(eci_kpi_href('under_review', $search)) ?>">
      <div class="n"><?= (int) $kpi['under_review'] ?></div>
      <div class="l">Under review</div>
    </a>
    <a class="kpi approved<?= $statusFilter === 'approved' ? ' is-active' : '' ?>" href="<?= eci_cell(eci_kpi_href('approved', $search)) ?>">
      <div class="n"><?= (int) $kpi['approved'] ?></div>
      <div class="l">Approved</div>
    </a>
    <a class="kpi rejected<?= $statusFilter === 'rejected' ? ' is-active' : '' ?>" href="<?= eci_cell(eci_kpi_href('rejected', $search)) ?>">
      <div class="n"><?= (int) $kpi['rejected'] ?></div>
      <div class="l">Rejected</div>
    </a>
    <div class="kpi rate" aria-label="Approval rate">
      <div class="n"><?= (int) $approvedRate ?>%</div>
      <div class="l">Approval rate</div>
    </div>
  </div>

  <form class="filters row g-2 align-items-center" method="get">
    <div class="col-md-3">
      <select class="form-select" name="status" aria-label="Filter by status">
        <?php foreach (['all' => 'All', 'pending' => 'Pending', 'under_review' => 'Under review', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $key => $label): ?>
        <option value="<?= $key ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-6">
      <input class="form-control" name="q" value="<?= eci_cell($search) ?>" placeholder="Name, email, reference, course" aria-label="Search applications">
    </div>
    <div class="col-md-3"><button class="btn btn-success w-100" style="background:#14532d;border-color:#14532d">Filter</button></div>
  </form>
  <p class="table-meta">Showing <?= count($rows) ?> of <?= (int) $kpi['total'] ?> application<?= $kpi['total'] === 1 ? '' : 's' ?><?= $statusFilter !== 'all' ? (' · status: ' . str_replace('_', ' ', $statusFilter)) : '' ?><?= $search !== '' ? (' · search: “' . eci_cell($search) . '”') : '' ?></p>
  <div class="table-responsive panel">
    <table class="table table-sm align-middle mb-0">
      <thead class="table-light">
        <tr><th>Student</th><th>Course</th><th>Documents</th><th>Status</th><th>Actions</th></tr>
      </thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="5" class="text-center text-muted py-4">No ECI applications match this view.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $row): ?>
        <?php
          $quals = json_decode((string) ($row['qualifications_json'] ?? ''), true);
          if (!is_array($quals)) {
              $quals = [];
          }
          $docs = array_filter([
              eci_doc_link((string) $row['passport_file'], 'Passport'),
              eci_doc_link((string) $row['transcripts_file'], 'Transcripts'),
              eci_doc_link((string) $row['cv_file'], 'CV'),
              eci_doc_link((string) $row['english_file'], 'English'),
              eci_doc_link((string) $row['photo_file'], 'Photo'),
          ]);
          $rowId = (int) $row['id'];
          $isApproved = (string) ($row['status'] ?? '') === 'approved';
          $emailedAt = $row['emailed_at'] ?? null;
        ?>
        <tr>
          <td>
            <strong><?= eci_cell(trim((string) $row['title'] . ' ' . (string) $row['first_name'] . ' ' . (string) $row['last_name'])) ?></strong><br>
            <span class="small text-muted"><?= eci_cell((string) $row['reference_id']) ?> · <?= eci_cell((string) $row['email']) ?><br>
            <?= eci_cell((string) $row['phone']) ?> · <?= eci_cell((string) $row['nationality']) ?></span>
          </td>
          <td>
            <?= eci_cell((string) $row['course_title']) ?><br>
            <span class="small text-muted"><?= eci_cell((string) $row['entry_month'] . ' ' . (string) $row['entry_year']) ?> · <?= eci_cell((string) $row['study_mode']) ?></span>
          </td>
          <td class="small"><?= $docs === [] ? '—' : implode(' · ', $docs) ?></td>
          <td>
            <span class="badge badge-<?= eci_cell((string) $row['status']) ?>"><?= eci_cell(str_replace('_', ' ', (string) $row['status'])) ?></span>
            <?php if ($isApproved): ?>
              <br><small class="text-muted"><?= $emailedAt !== null && $emailedAt !== '' ? ('Email sent ' . eci_cell((string) $emailedAt)) : (!empty($row['email_attempted_at']) ? 'Email unconfirmed' : 'Email pending') ?></small>
            <?php endif; ?>
            <form method="post" class="d-flex gap-1 mt-2">
              <input type="hidden" name="action" value="update_status">
              <input type="hidden" name="application_id" value="<?= $rowId ?>">
              <input type="hidden" name="admin_notes" value="<?= eci_cell((string) ($row['admin_notes'] ?? '')) ?>">
              <?php foreach ($defaultRecipients as $email): ?>
              <input type="hidden" name="recipients[]" value="<?= eci_cell($email) ?>">
              <?php endforeach; ?>
              <select name="status" class="form-select form-select-sm">
                <?php foreach (['pending', 'under_review', 'approved', 'rejected'] as $st): ?>
                <option value="<?= $st ?>" <?= $row['status'] === $st ? 'selected' : '' ?>><?= str_replace('_', ' ', $st) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="btn btn-sm btn-outline-dark" type="submit" title="<?= $isApproved ? 'Save status' : 'Saving as approved also emails the checked recipients' ?>">Save</button>
            </form>
          </td>
          <td style="min-width:220px">
            <form method="post" class="d-flex flex-column gap-1">
              <input type="hidden" name="application_id" value="<?= $rowId ?>">
              <input type="hidden" name="admin_notes" value="<?= eci_cell((string) ($row['admin_notes'] ?? '')) ?>">
              <div class="small text-muted">Send package to:</div>
              <?php foreach ($toOptions as $email => $label): ?>
              <div class="form-check m-0">
                <input class="form-check-input" type="checkbox" name="recipients[]" value="<?= eci_cell($email) ?>" id="r<?= $rowId ?>_<?= md5($email) ?>" <?= in_array($email, $defaultRecipients, true) ? 'checked' : '' ?>>
                <label class="form-check-label small" for="r<?= $rowId ?>_<?= md5($email) ?>"><?= eci_cell($label) ?></label>
              </div>
              <?php endforeach; ?>
              <div class="small text-muted mb-1">CC: <?= eci_cell($ccEmail) ?></div>
              <?php if ($isApproved): ?>
              <input type="hidden" name="action" value="resend_email">
              <button class="btn btn-sm btn-outline-success" type="submit" onclick="return confirm('Resend approved application email with attachments to the checked addresses?');">Resend email</button>
              <?php else: ?>
              <input type="hidden" name="action" value="update_status">
              <input type="hidden" name="status" value="approved">
              <button class="btn btn-sm btn-success" type="submit" onclick="return confirm('Approve and email this application to the checked addresses?');">Approve &amp; email</button>
              <?php endif; ?>
            </form>
          </td>
        </tr>
        <tr>
          <td colspan="5" class="bg-light">
            <details>
              <summary>Full application</summary>
              <div class="row small py-2">
                <div class="col-md-6">
                  <div>Previous family name: <?= eci_cell((string) $row['previous_family_name']) ?></div>
                  <div>Gender: <?= eci_cell((string) $row['gender']) ?> · Date of birth: <?= eci_cell((string) $row['date_of_birth']) ?></div>
                  <div>English first language: <?= eci_cell((string) $row['english_first']) ?></div>
                  <div>Disability: <?= eci_cell((string) $row['disability']) ?></div>
                  <div>Studied at ECI: <?= eci_cell((string) $row['studied_before']) ?> <?= eci_cell((string) $row['studied_details']) ?></div>
                  <div>Permanent address: <?= nl2br(eci_cell((string) $row['permanent_address'])) ?></div>
                  <div>Correspondence: <?= nl2br(eci_cell((string) $row['correspondence_address'])) ?></div>
                  <div>WhatsApp / Skype: <?= eci_cell((string) $row['whatsapp']) ?></div>
                  <div>LinkedIn: <?= eci_cell((string) $row['linkedin']) ?></div>
                </div>
                <div class="col-md-6">
                  <div>Criminal conviction: <?= eci_cell((string) $row['criminal_conviction']) ?></div>
                  <div>Ethnic origin: <?= eci_cell((string) $row['ethnic_origin']) ?></div>
                  <div>English test: <?= eci_cell((string) $row['english_test']) ?> <?= eci_cell((string) $row['english_result']) ?></div>
                  <div>Agent: <?= eci_cell((string) $row['via_agent']) ?> <?= eci_cell((string) $row['agent_details']) ?></div>
                  <div>Signature: <?= eci_cell((string) $row['signature_name']) ?> · <?= eci_cell((string) $row['signature_date']) ?></div>
                  <div class="mt-1"><strong>Qualifications</strong>
                    <ul class="mb-0">
                      <?php foreach ($quals as $qual): ?>
                      <li><?= eci_cell((string) ($qual['qualification'] ?? '')) ?> — <?= eci_cell((string) ($qual['grade'] ?? '')) ?> — <?= eci_cell((string) ($qual['completion'] ?? '')) ?> — <?= eci_cell((string) ($qual['establishment'] ?? '')) ?></li>
                      <?php endforeach; ?>
                    </ul>
                  </div>
                </div>
              </div>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
</body>
</html>
