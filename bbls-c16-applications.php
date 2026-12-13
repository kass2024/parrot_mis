<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/bbls_c16_schema.php';
require_once __DIR__ . '/helpers/secure_file.php';

bbls_c16_ensure_schema($conn);

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
if ($adminId <= 0) {
    header('Location: admin-login.php');
    exit;
}

$notice = '';
$error = '';
$defaultRecipients = bbls_c16_load_recipient_prefs();
$toOptions = bbls_c16_approval_to_options();
$ccEmail = bbls_c16_approval_cc_email();
$programTitle = bbls_c16_program_title();
$proofTypes = bbls_c16_french_proof_types();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? 'update_status');

    if ($action === 'save_recipients') {
        $picked = bbls_c16_normalize_approval_recipients($_POST['recipients'] ?? []);
        bbls_c16_save_recipient_prefs($picked);
        $defaultRecipients = $picked;
        $notice = 'Approval email recipients saved. CC stays ' . $ccEmail . '.';
    } else {
        $appId = (int) ($_POST['application_id'] ?? 0);
        $status = (string) ($_POST['status'] ?? '');
        $allowed = ['pending', 'under_review', 'approved', 'rejected'];
        $recipients = bbls_c16_normalize_approval_recipients($_POST['recipients'] ?? $defaultRecipients);

        if ($appId <= 0) {
            $error = 'Could not update that application.';
        } else {
            $fetch = $conn->prepare('SELECT * FROM bbls_c16_applications WHERE id = ? LIMIT 1');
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
                    $notifyCandidate = (string) ($_POST['notify_candidate'] ?? '') === '1';
                    $conn->query('UPDATE bbls_c16_applications SET email_attempted_at = NOW() WHERE id = ' . $appId);
                    $result = bbls_c16_send_approved_application($app, $recipients, $notifyCandidate);
                    if (!empty($result['ok'])) {
                        $conn->query('UPDATE bbls_c16_applications SET emailed_at = NOW() WHERE id = ' . $appId);
                        $notice = 'Approval email resent to ' . implode(', ', $result['recipients'] ?? $recipients) . ' (CC: ' . $ccEmail . ').';
                        if (!empty($result['applicant_skipped'])) {
                            $notice .= ' Candidate was not notified.';
                        } elseif (empty($result['applicant_ok'])) {
                            $notice .= ' Candidate notice failed: ' . (string) ($result['applicant_error'] ?? 'unknown error') . '.';
                        } else {
                            $notice .= ' Candidate was also notified.';
                        }
                    } else {
                        $error = 'Email failed: ' . (string) ($result['error'] ?? 'unknown error');
                    }
                }
            } elseif (in_array($status, $allowed, true)) {
                $note = trim((string) ($_POST['admin_notes'] ?? ''));
                $notifyCandidate = (string) ($_POST['notify_candidate'] ?? '') === '1';
                $previousStatus = (string) ($app['status'] ?? '');
                $stmt = $conn->prepare('UPDATE bbls_c16_applications SET status = ?, admin_notes = ? WHERE id = ?');
                if (!$stmt) {
                    $error = 'Could not update that application.';
                } else {
                    $stmt->bind_param('ssi', $status, $note, $appId);
                    $stmt->execute();
                    $stmt->close();
                    $notice = 'Application updated.';
                    $app['status'] = $status;
                    $app['admin_notes'] = $note;

                    if ($status === 'approved') {
                        $conn->query('UPDATE bbls_c16_applications SET email_attempted_at = NOW() WHERE id = ' . $appId);
                        $result = bbls_c16_send_approved_application($app, $recipients, $notifyCandidate);
                        if (!empty($result['ok'])) {
                            $conn->query('UPDATE bbls_c16_applications SET emailed_at = NOW() WHERE id = ' . $appId);
                            $notice = 'Approved and emailed to ' . implode(', ', $result['recipients'] ?? $recipients) . ' (CC: ' . $ccEmail . ').';
                            if (!empty($result['applicant_skipped'])) {
                                $notice .= ' Candidate was not notified.';
                            } elseif (empty($result['applicant_ok'])) {
                                $notice .= ' Candidate notice failed: ' . (string) ($result['applicant_error'] ?? 'unknown error') . '.';
                            } else {
                                $notice .= ' Candidate was also notified.';
                            }
                        } else {
                            $notice = 'Approved, but office email failed: ' . (string) ($result['error'] ?? 'unknown error') . ' Use Resend email.';
                            if ($notifyCandidate) {
                                $applicantOnly = bbls_c16_notify_applicant($app, 'approved');
                                if (!empty($applicantOnly['ok'])) {
                                    $notice .= ' Candidate approval notice was still sent.';
                                }
                            }
                        }
                    } elseif ($status !== $previousStatus) {
                        if ($notifyCandidate) {
                            $applicantResult = bbls_c16_notify_applicant($app, $status);
                            if (!empty($applicantResult['ok'])) {
                                $notice = 'Status set to ' . str_replace('_', ' ', $status) . ' and candidate notified by email.';
                            } else {
                                $notice = 'Status updated, but candidate email failed: ' . (string) ($applicantResult['error'] ?? 'unknown error') . '.';
                            }
                        } else {
                            $notice = 'Status set to ' . str_replace('_', ' ', $status) . '. Candidate was not notified.';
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
    $where[] = '(first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR reference_id LIKE ? OR nationality LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
    $types .= 'sssss';
}
$sql = 'SELECT * FROM bbls_c16_applications WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT 300';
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
            $fullName = 'Candidate';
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
      h1{font-size:16px;margin:0 0 4px;color:#0b3a5b}
      .meta{color:#64748b;margin:0 0 14px;font-size:11px}
      table{width:100%;border-collapse:collapse}
      th,td{border:1px solid #d7e7dc;padding:8px 10px;vertical-align:top;text-align:left}
      th{background:#eff6ff;color:#0b3a5b;font-size:11px;text-transform:uppercase;letter-spacing:.03em}
      td.num{width:36px;color:#64748b;text-align:center}
    </style></head><body>
      <h1>BBLS C16 — Names &amp; contacts</h1>
      <p class="meta">' . htmlspecialchars($programTitle, ENT_QUOTES, 'UTF-8') . ' · '
        . htmlspecialchars($filterLabel, ENT_QUOTES, 'UTF-8')
        . ' · ' . (int) count($rows) . ' candidate(s) · Generated ' . htmlspecialchars($generated, ENT_QUOTES, 'UTF-8') . '</p>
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
    $file = 'bbls-c16-contacts-' . date('Ymd-His') . '.pdf';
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
     FROM bbls_c16_applications"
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

function bbls_doc_link(string $path, string $label): string
{
    $rel = function_exists('pcvc_norm_upload_rel_path') ? pcvc_norm_upload_rel_path($path) : $path;
    if ($rel === '') {
        return '';
    }
    $url = function_exists('pcvc_secure_file_url') ? pcvc_secure_file_url($rel) : $rel;

    return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
}

function bbls_cell(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function bbls_kpi_href(string $status, string $search): string
{
    $q = ['status' => $status];
    if ($search !== '') {
        $q['q'] = $search;
    }

    return 'bbls-c16-applications.php?' . http_build_query($q);
}

function bbls_export_pdf_href(string $status, string $search): string
{
    $q = ['export' => 'pdf', 'status' => $status];
    if ($search !== '') {
        $q['q'] = $search;
    }

    return 'bbls-c16-applications.php?' . http_build_query($q);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>BBLS C16 applications</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
:root {
  --ink:#0f172a; --muted:#64748b; --line:#d7e7dc; --deep:#0b3a5b; --sky:#0284c7;
}
body { background:linear-gradient(180deg,#eef4f8,#f8fafc 40%,#fff); color:var(--ink); font-family:"Segoe UI",system-ui,sans-serif; }
.wrap { max-width:1280px; margin:0 auto; padding:1.2rem; }
.hero {
  background:linear-gradient(135deg,#0b3a5b,#14532d 55%,#0284c7);
  color:#fff; border-radius:18px; padding:18px 18px 16px; margin-bottom:14px;
  box-shadow:0 14px 30px rgba(11,58,91,.16);
  display:flex; flex-wrap:wrap; justify-content:space-between; gap:12px; align-items:center;
}
.hero h1 { margin:0; font-size:clamp(1rem,2.4vw,1.35rem); font-weight:800; line-height:1.25; }
.hero p { margin:4px 0 0; opacity:.92; font-size:.9rem; }
.hero-actions { display:flex; flex-wrap:wrap; gap:8px; }
.hero .btn { border:0; font-weight:750; border-radius:12px; text-decoration:none; display:inline-flex; align-items:center; padding:10px 14px; }
.hero .btn-light { background:#fff; color:#0b3a5b; }
.hero .btn-pdf { background:#0f172a; color:#fff; }
.kpi-grid { display:grid; grid-template-columns:repeat(6,minmax(0,1fr)); gap:10px; margin-bottom:14px; }
@media (max-width:1100px){ .kpi-grid { grid-template-columns:repeat(3,minmax(0,1fr)); } }
@media (max-width:640px){ .kpi-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } .wrap { padding:.8rem; } }
.kpi {
  display:block; text-decoration:none; color:inherit; background:#fff; border:1px solid var(--line);
  border-radius:16px; padding:14px 14px 12px; box-shadow:0 8px 20px rgba(15,23,42,.04);
}
.kpi.is-active { border-color:#0b3a5b; box-shadow:0 0 0 2px rgba(11,58,91,.18); }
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
      <h1><?= bbls_cell($programTitle) ?></h1>
      <p>BBLS C16 applications — approve and email the package to selected addresses.</p>
    </div>
    <div class="hero-actions">
      <a class="btn btn-pdf" href="<?= bbls_cell(bbls_export_pdf_href($statusFilter, $search)) ?>">PDF export</a>
      <a class="btn btn-light" href="bbls-c16-application.php?staff=1">Add candidate</a>
    </div>
  </div>

  <?php if ($notice !== ''): ?><p class="alert alert-success" role="status"><?= bbls_cell($notice) ?></p><?php endif; ?>
  <?php if ($error !== ''): ?><p class="alert alert-danger" role="alert"><?= bbls_cell($error) ?></p><?php endif; ?>

  <div class="panel p-3 mb-3">
    <h2 class="h6 mb-2">Send approved application to</h2>
    <p class="text-muted small mb-2">Tick which addresses receive the approved package (form + documents). CC is always included.</p>
    <form method="post" class="row g-2 align-items-end">
      <input type="hidden" name="action" value="save_recipients">
      <?php foreach ($toOptions as $email => $label): ?>
      <div class="col-md-4">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="recipients[]" value="<?= bbls_cell($email) ?>" id="pref_<?= md5($email) ?>" <?= in_array($email, $defaultRecipients, true) ? 'checked' : '' ?>>
          <label class="form-check-label" for="pref_<?= md5($email) ?>"><?= bbls_cell($label) ?></label>
        </div>
      </div>
      <?php endforeach; ?>
      <div class="col-md-8">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" checked disabled id="pref_cc">
          <label class="form-check-label" for="pref_cc">CC: <?= bbls_cell($ccEmail) ?> (always)</label>
        </div>
      </div>
      <div class="col-12">
        <button type="submit" class="btn btn-sm btn-dark">Save email defaults</button>
      </div>
    </form>
  </div>

  <div class="kpi-grid" aria-label="BBLS C16 application KPIs">
    <a class="kpi<?= $statusFilter === 'all' ? ' is-active' : '' ?>" href="<?= bbls_cell(bbls_kpi_href('all', $search)) ?>">
      <div class="n"><?= (int) $kpi['total'] ?></div>
      <div class="l">All applications</div>
    </a>
    <a class="kpi pending<?= $statusFilter === 'pending' ? ' is-active' : '' ?>" href="<?= bbls_cell(bbls_kpi_href('pending', $search)) ?>">
      <div class="n"><?= (int) $kpi['pending'] ?></div>
      <div class="l">Pending</div>
    </a>
    <a class="kpi review<?= $statusFilter === 'under_review' ? ' is-active' : '' ?>" href="<?= bbls_cell(bbls_kpi_href('under_review', $search)) ?>">
      <div class="n"><?= (int) $kpi['under_review'] ?></div>
      <div class="l">Under review</div>
    </a>
    <a class="kpi approved<?= $statusFilter === 'approved' ? ' is-active' : '' ?>" href="<?= bbls_cell(bbls_kpi_href('approved', $search)) ?>">
      <div class="n"><?= (int) $kpi['approved'] ?></div>
      <div class="l">Approved</div>
    </a>
    <a class="kpi rejected<?= $statusFilter === 'rejected' ? ' is-active' : '' ?>" href="<?= bbls_cell(bbls_kpi_href('rejected', $search)) ?>">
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
      <input class="form-control" name="q" value="<?= bbls_cell($search) ?>" placeholder="Name, email, reference, nationality" aria-label="Search applications">
    </div>
    <div class="col-md-3"><button class="btn btn-success w-100" style="background:#0b3a5b;border-color:#0b3a5b">Filter</button></div>
  </form>
  <p class="table-meta">Showing <?= count($rows) ?> of <?= (int) $kpi['total'] ?> application<?= $kpi['total'] === 1 ? '' : 's' ?><?= $statusFilter !== 'all' ? (' · status: ' . str_replace('_', ' ', $statusFilter)) : '' ?><?= $search !== '' ? (' · search: “' . bbls_cell($search) . '”') : '' ?></p>
  <div class="table-responsive panel">
    <table class="table table-sm align-middle mb-0">
      <thead class="table-light">
        <tr><th>Candidate</th><th>French proof</th><th>Documents</th><th>Status</th><th>Actions</th></tr>
      </thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="5" class="text-center text-muted py-4">No BBLS C16 applications match this view.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $row): ?>
        <?php
          $proofKey = (string) ($row['french_proof_type'] ?? '');
          $docs = array_filter([
              bbls_doc_link((string) $row['cv_file'], 'CV'),
              bbls_doc_link((string) $row['passport_file'], 'Passport'),
              bbls_doc_link((string) $row['photo_file'], 'Photo'),
              bbls_doc_link((string) $row['french_file'], 'French'),
          ]);
          $rowId = (int) $row['id'];
          $isApproved = (string) ($row['status'] ?? '') === 'approved';
          $emailedAt = $row['emailed_at'] ?? null;
        ?>
        <tr>
          <td>
            <strong><?= bbls_cell(trim((string) $row['title'] . ' ' . (string) $row['first_name'] . ' ' . (string) $row['last_name'])) ?></strong><br>
            <span class="small text-muted"><?= bbls_cell((string) $row['reference_id']) ?> · <?= bbls_cell((string) $row['email']) ?><br>
            <?= bbls_cell((string) $row['phone']) ?> · <?= bbls_cell((string) $row['nationality']) ?></span>
          </td>
          <td class="small"><?= bbls_cell($proofTypes[$proofKey] ?? $proofKey) ?></td>
          <td class="small"><?= $docs === [] ? '—' : implode(' · ', $docs) ?></td>
          <td>
            <span class="badge badge-<?= bbls_cell((string) $row['status']) ?>"><?= bbls_cell(str_replace('_', ' ', (string) $row['status'])) ?></span>
            <?php if ($isApproved): ?>
              <br><small class="text-muted"><?= $emailedAt !== null && $emailedAt !== '' ? ('Email sent ' . bbls_cell((string) $emailedAt)) : (!empty($row['email_attempted_at']) ? 'Email unconfirmed' : 'Email pending') ?></small>
            <?php endif; ?>
            <form method="post" class="d-flex flex-column gap-1 mt-2">
              <input type="hidden" name="action" value="update_status">
              <input type="hidden" name="application_id" value="<?= $rowId ?>">
              <input type="hidden" name="admin_notes" value="<?= bbls_cell((string) ($row['admin_notes'] ?? '')) ?>">
              <?php foreach ($defaultRecipients as $email): ?>
              <input type="hidden" name="recipients[]" value="<?= bbls_cell($email) ?>">
              <?php endforeach; ?>
              <div class="d-flex gap-1">
                <select name="status" class="form-select form-select-sm">
                  <?php foreach (['pending', 'under_review', 'approved', 'rejected'] as $st): ?>
                  <option value="<?= $st ?>" <?= $row['status'] === $st ? 'selected' : '' ?>><?= str_replace('_', ' ', $st) ?></option>
                  <?php endforeach; ?>
                </select>
                <button class="btn btn-sm btn-outline-dark" type="submit">Save</button>
              </div>
              <div class="form-check m-0">
                <input class="form-check-input" type="checkbox" name="notify_candidate" value="1" id="notify_status_<?= $rowId ?>" checked>
                <label class="form-check-label small" for="notify_status_<?= $rowId ?>">Notify candidate on this action</label>
              </div>
            </form>
          </td>
          <td style="min-width:220px">
            <form method="post" class="d-flex flex-column gap-1">
              <input type="hidden" name="application_id" value="<?= $rowId ?>">
              <input type="hidden" name="admin_notes" value="<?= bbls_cell((string) ($row['admin_notes'] ?? '')) ?>">
              <div class="small text-muted">Send package to:</div>
              <?php foreach ($toOptions as $email => $label): ?>
              <div class="form-check m-0">
                <input class="form-check-input" type="checkbox" name="recipients[]" value="<?= bbls_cell($email) ?>" id="r<?= $rowId ?>_<?= md5($email) ?>" <?= in_array($email, $defaultRecipients, true) ? 'checked' : '' ?>>
                <label class="form-check-label small" for="r<?= $rowId ?>_<?= md5($email) ?>"><?= bbls_cell($label) ?></label>
              </div>
              <?php endforeach; ?>
              <div class="small text-muted mb-1">CC: <?= bbls_cell($ccEmail) ?></div>
              <div class="form-check m-0 mb-1">
                <input class="form-check-input" type="checkbox" name="notify_candidate" value="1" id="notify_action_<?= $rowId ?>" checked>
                <label class="form-check-label small" for="notify_action_<?= $rowId ?>">Notify candidate on this action</label>
              </div>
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
                  <div>Gender: <?= bbls_cell((string) $row['gender']) ?> · Date of birth: <?= bbls_cell((string) $row['date_of_birth']) ?></div>
                  <div>WhatsApp: <?= bbls_cell((string) $row['whatsapp']) ?></div>
                  <div>Address: <?= nl2br(bbls_cell((string) $row['address'])) ?></div>
                </div>
                <div class="col-md-6">
                  <div>French proof: <?= bbls_cell($proofTypes[$proofKey] ?? $proofKey) ?></div>
                  <div>Source: <?= bbls_cell((string) ($row['source'] ?? '')) ?></div>
                  <div>Submitted: <?= bbls_cell((string) ($row['created_at'] ?? '')) ?></div>
                  <div>Notes: <?= nl2br(bbls_cell((string) ($row['admin_notes'] ?? ''))) ?></div>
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
