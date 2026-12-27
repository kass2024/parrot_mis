<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/weekly_focus_study_platforms.php';
require_once __DIR__ . '/helpers/weekly_focus_document_import.php';

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
if ($adminId < 1) {
    header('Location: admin-login.php');
    exit;
}
if (!pcvc_wfsp_can_view($conn, $adminId)) {
    http_response_code(403);
    echo 'You do not have access to this page.';
    exit;
}

$canEdit = pcvc_wfsp_can_edit($conn, $adminId);
pcvc_wfsp_seed_if_empty($conn);
$currentWeek = pcvc_wfsp_week_start();
$selectedWeek = $currentWeek;

if (empty($_SESSION['wfsp_csrf'])) {
    $_SESSION['wfsp_csrf'] = bin2hex(random_bytes(16));
}
$csrf = (string) $_SESSION['wfsp_csrf'];
$notice = '';
$noticeType = 'ok';
$preview = null;
$applied = null;

$preview = $_SESSION['wfsp_doc_preview'] ?? null;
if (!is_array($preview) || (string) ($preview['week_start'] ?? '') !== $currentWeek
    || !is_array($preview['rows'] ?? null) || $preview['rows'] === []) {
    $preview = null;
    unset($_SESSION['wfsp_doc_preview']);
}
$applied = $_SESSION['wfsp_doc_applied'] ?? null;
if (!is_array($applied) || (string) ($applied['week_start'] ?? '') !== $currentWeek
    || !is_array($applied['rows'] ?? null) || $applied['rows'] === []) {
    $applied = null;
    unset($_SESSION['wfsp_doc_applied']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? 'save_plan');
    if (!$canEdit) {
        http_response_code(403);
        $notice = 'Only the superadmin can update the weekly focus.';
        $noticeType = 'err';
    } elseif (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $notice = 'The form expired. Reload the page and try again.';
        $noticeType = 'err';
    } elseif ($action === 'analyze_document') {
        $isAjax = (($_POST['ajax'] ?? '') === '1')
            || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $file = $_FILES['document'] ?? null;
        $uploadError = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $originalName = is_array($file) ? trim((string) ($file['name'] ?? 'document')) : 'document';
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $importError = '';
        $analysisRows = [];
        if (!is_array($file) || $uploadError === UPLOAD_ERR_NO_FILE) {
            $importError = 'Choose a .docx or .pdf document to analyze.';
        } elseif ($uploadError !== UPLOAD_ERR_OK) {
            $importError = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The uploaded document is too large for this server.'
                : 'The document could not be uploaded. Please try again.';
        } elseif (!in_array($ext, ['docx', 'pdf'], true)) {
            $importError = 'Only .docx and .pdf documents can be analyzed.';
        } else {
            try {
                $analysis = pcvc_wfsp_analyze_document_file((string) ($file['tmp_name'] ?? ''), $originalName);
                if (!$analysis['ok']) {
                    $importError = (string) $analysis['error'];
                } else {
                    $analysisRows = array_slice($analysis['rows'], 0, 500);
                }
            } catch (Throwable $e) {
                error_log('[weekly_focus] document import: ' . $e->getMessage());
                $importError = 'The document could not be analyzed. Please try again.';
            }
        }
        if ($importError !== '') {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'error' => $importError]);
                exit;
            }
            $notice = $importError;
            $noticeType = 'err';
        } else {
            $_SESSION['wfsp_doc_preview'] = [
                'file' => basename($originalName),
                'week_start' => $currentWeek,
                'rows' => $analysisRows,
                'created_at' => time(),
            ];
            unset($_SESSION['wfsp_doc_applied']);
            session_write_close();
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'count' => count($analysisRows), 'file' => basename($originalName)]);
                exit;
            }
            header('Location: weekly-focus-study-application-platforms.php?preview=1', true, 303);
            exit;
        }
    } elseif ($action === 'apply_import') {
        if ($preview === null) {
            $notice = 'There is no extracted preview to apply. Upload and analyze the document again.';
            $noticeType = 'err';
        } else {
            $_SESSION['wfsp_doc_applied'] = [
                'file' => (string) ($preview['file'] ?? 'document'),
                'week_start' => $currentWeek,
                'rows' => pcvc_wfsp_sort_rows($preview['rows']),
            ];
            unset($_SESSION['wfsp_doc_preview']);
            session_write_close();
            header('Location: weekly-focus-study-application-platforms.php?applied=1', true, 303);
            exit;
        }
    } elseif ($action === 'discard_import') {
        unset($_SESSION['wfsp_doc_preview'], $_SESSION['wfsp_doc_applied']);
        session_write_close();
        header('Location: weekly-focus-study-application-platforms.php', true, 303);
        exit;
    } else {
        $before = pcvc_wfsp_load_rows($conn, $selectedWeek);
        $after = pcvc_wfsp_sort_rows(pcvc_wfsp_normalize_posted_rows($_POST));
        $wasSaved = pcvc_wfsp_week_is_saved($conn, $selectedWeek);
        if ($after === []) {
            $notice = 'Add at least one platform before saving.';
            $noticeType = 'err';
        } elseif ($wasSaved && pcvc_wfsp_rows_signature($before) === pcvc_wfsp_rows_signature($after)) {
            $notice = 'No changes to save, so staff were not notified.';
            unset($_SESSION['wfsp_doc_applied']);
            $applied = null;
        } else {
            try {
                pcvc_wfsp_save_rows($conn, $after, $selectedWeek);
                unset($_SESSION['wfsp_doc_applied'], $_SESSION['wfsp_doc_preview']);
                $applied = null;
                $summary = pcvc_wfsp_change_summary($before, $after);
                if (!$wasSaved) {
                    $summary = "New plan created for this week.\n" . $summary;
                }
                $me = $conn->prepare('SELECT username, first_name, last_name, full_name FROM admins WHERE id = ? LIMIT 1');
                $byName = 'Superadmin';
                if ($me) {
                    $me->bind_param('i', $adminId);
                    $me->execute();
                    $meRow = $me->get_result()->fetch_assoc();
                    $me->close();
                    if ($meRow) {
                        $byName = pcvc_wfsp_admin_name($meRow);
                    }
                }
                $notify = pcvc_wfsp_notify_staff($conn, $adminId, $byName, $summary, $after, $selectedWeek);
                $notice = 'Weekly focus for ' . pcvc_wfsp_week_label($selectedWeek) . ' saved. Staff notified: '
                    . $notify['recipients'] . ' staff, '
                    . 'email sent ' . $notify['email_sent'] . ' (failed ' . $notify['email_failed'] . '), '
                    . 'WhatsApp sent ' . $notify['whatsapp_sent'] . ' (failed ' . $notify['whatsapp_failed'] . ').';
            } catch (Throwable $e) {
                error_log('[weekly_focus] save: ' . $e->getMessage());
                $notice = 'The weekly focus could not be saved. Please try again.';
                $noticeType = 'err';
            }
        }
    }
}

if ($notice === '' && $preview !== null && isset($_GET['preview'])) {
    $notice = 'Document analyzed: ' . count($preview['rows']) . ' platforms extracted from '
        . (string) ($preview['file'] ?? 'document') . '. Review the extracted preview below before applying it to the list.';
}
if ($notice === '' && $applied !== null && isset($_GET['applied'])) {
    $notice = 'Extracted list loaded into the editor below. Review or adjust the rows, then click Save weekly plan and notify staff to save it to the database.';
}

$rows = $applied !== null ? $applied['rows'] : pcvc_wfsp_load_rows($conn, $currentWeek);
$assignedPeople = array_map(static fn ($row) => (string) ($row['person_in_charge'] ?? ''), $rows);
$staffChoices = $canEdit ? pcvc_wfsp_staff_choices($conn, $assignedPeople) : [];

$personSelectHtml = static function (int|string $index, string $saved) use ($staffChoices): string {
    $mapped = pcvc_wfsp_selected_people($saved, $staffChoices);
    $html = '<input type="hidden" name="person_in_charge_original[' . $index . ']" value="' . pcvc_wfsp_h($saved) . '">';
    $html .= '<input type="hidden" class="person-changed" name="person_in_charge_changed[' . $index . ']" value="0">';
    $html .= '<select class="person-select" name="person_in_charge[' . $index . '][]" multiple data-placeholder="Select staff">';
    $options = $staffChoices;
    foreach ($mapped['extra'] as $extra) {
        $options[] = $extra;
    }
    foreach ($options as $option) {
        $isSelected = in_array($option['value'], $mapped['selected'], true);
        $html .= '<option value="' . pcvc_wfsp_h($option['value']) . '"' . ($isSelected ? ' selected' : '') . '>'
            . pcvc_wfsp_h($option['label']) . '</option>';
    }
    $html .= '</select>';
    $tokens = pcvc_wfsp_split_people($saved);
    $unique = array_unique(array_map('pcvc_wfsp_name_key', $tokens));
    if (count($tokens) > count($unique)) {
        $html .= '<div class="person-saved">Saved: ' . pcvc_wfsp_h($saved) . '</div>';
    }
    return $html;
};
$institutionChoices = $canEdit ? pcvc_wfsp_institution_choices($conn) : [];
$institutionSelectHtml = static function (int|string $index, string $saved) use ($institutionChoices): string {
    $mapped = pcvc_wfsp_selected_institutions($saved, $institutionChoices);
    $html = '<input type="hidden" name="institutions_original[' . $index . ']" value="' . pcvc_wfsp_h($saved) . '">';
    $html .= '<input type="hidden" class="institution-changed" name="institutions_changed[' . $index . ']" value="0">';
    $html .= '<select class="institution-select" name="institutions[' . $index . '][]" multiple data-placeholder="Select or type a college">';
    $options = $institutionChoices;
    foreach ($mapped['extra'] as $extra) {
        $options[] = $extra;
    }
    foreach ($options as $option) {
        $isSelected = in_array($option, $mapped['selected'], true);
        $html .= '<option value="' . pcvc_wfsp_h($option) . '"' . ($isSelected ? ' selected' : '') . '>'
            . pcvc_wfsp_h($option) . '</option>';
    }
    $html .= '</select>';
    $html .= '<div class="manual-college">'
        . '<input type="text" class="manual-college-input" placeholder="College not listed? Type it here" maxlength="255" onkeydown="if(event.key===\'Enter\'){event.preventDefault();addManualCollege(this);}">'
        . '<button type="button" class="secondary manual-college-add" onclick="addManualCollege(this)">Add</button>'
        . '</div>';
    $html .= '<div class="field-hint">Select a college from the system, or add one manually if it is not listed.</div>';
    return $html;
};
$portalChoices = $canEdit ? pcvc_wfsp_portal_choices($conn) : [];
$portalSelectHtml = static function (int|string $index, string $saved) use ($portalChoices): string {
    $selected = pcvc_wfsp_selected_portal($saved, $portalChoices);
    $options = $portalChoices;
    if ($selected !== '' && !in_array($selected, $options, true)) {
        $options[] = $selected;
        usort($options, 'strcasecmp');
    }
    $html = '<input type="hidden" name="portal_channel_original[' . $index . ']" value="' . pcvc_wfsp_h($saved) . '">';
    $html .= '<input type="hidden" class="portal-changed" name="portal_channel_changed[' . $index . ']" value="0">';
    $html .= '<select class="portal-select" name="portal_channel[' . $index . ']" data-placeholder="Select portal or channel">';
    $html .= '<option value=""></option>';
    foreach ($options as $option) {
        $html .= '<option value="' . pcvc_wfsp_h($option) . '"' . ($option === $selected ? ' selected' : '') . '>'
            . pcvc_wfsp_h($option) . '</option>';
    }
    $html .= '</select>';
    $html .= '<div class="manual-college">'
        . '<input type="text" class="manual-portal-input" placeholder="Portal not listed? Type it here" maxlength="255" onkeydown="if(event.key===\'Enter\'){event.preventDefault();addManualPortal(this);}">'
        . '<button type="button" class="secondary manual-college-add" onclick="addManualPortal(this)">Add</button>'
        . '</div>';
    $html .= '<div class="field-hint">Select a portal or channel from the system, or add one manually if it is not listed.</div>';
    return $html;
};
$weekSaved = pcvc_wfsp_week_is_saved($conn, $currentWeek);
$last = pcvc_wfsp_last_update($conn, $currentWeek);
$weekLabel = pcvc_wfsp_week_label($currentWeek);

$yesCount = 0;
$noCount = 0;
$unsetCount = 0;
foreach ($rows as $row) {
    $focus = strtolower(ltrim((string) $row['focused_this_week']));
    if (str_starts_with($focus, 'yes')) {
        $yesCount++;
    } elseif (str_starts_with($focus, 'no')) {
        $noCount++;
    } else {
        $unsetCount++;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Weekly focus Study Application Platforms</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<?php if ($canEdit): ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
<?php endif; ?>
<style>
  :root {
    --green:#14532d;
    --green-2:#15803d;
    --green-3:#22c55e;
    --green-soft:#ecfdf5;
    --ink:#0f172a;
    --muted:#64748b;
    --line:#e2e8f0;
    --card:#ffffff;
    --gold:#d97706;
    --radius:22px;
    --shadow:0 18px 44px rgba(15,23,42,.08);
  }
  * { box-sizing:border-box; }
  html { scroll-behavior:smooth; }
  body {
    margin:0;
    font-family:"Segoe UI", Inter, Arial, sans-serif;
    background:
      radial-gradient(circle at 8% -5%, rgba(34,197,94,.14), transparent 34%),
      radial-gradient(circle at 95% 12%, rgba(21,128,61,.08), transparent 30%),
      linear-gradient(180deg, #f4f8f5 0%, #eef4f0 100%);
    color:var(--ink);
    min-height:100vh;
  }
  .wrap { max-width:1360px; margin:0 auto; padding:28px 22px 64px; }

  /* HERO */
  .hero {
    position:relative;
    overflow:hidden;
    display:flex;
    justify-content:space-between;
    gap:26px;
    align-items:flex-end;
    background:linear-gradient(125deg, #0b2f1c 0%, #14532d 45%, #15803d 100%);
    color:#fff;
    border-radius:26px;
    padding:32px 34px;
    margin-bottom:20px;
    box-shadow:0 24px 54px rgba(20,83,45,.26);
  }
  .hero::before {
    content:"";
    position:absolute;
    right:-90px;
    top:-120px;
    width:330px;
    height:330px;
    border-radius:50%;
    background:rgba(255,255,255,.08);
  }
  .hero::after {
    content:"";
    position:absolute;
    right:160px;
    bottom:-150px;
    width:260px;
    height:260px;
    border-radius:50%;
    background:rgba(255,255,255,.05);
  }
  .hero > div { position:relative; z-index:1; }
  .eyebrow { font-size:11px; letter-spacing:.16em; text-transform:uppercase; opacity:.82; margin-bottom:10px; font-weight:800; }
  .hero h1 { margin:0 0 8px; font-size:32px; line-height:1.15; letter-spacing:-.025em; }
  .hero p { margin:0; opacity:.9; max-width:700px; font-size:14px; line-height:1.55; }
  .week-badge {
    display:inline-flex;
    align-items:center;
    gap:8px;
    margin-top:16px;
    background:rgba(255,255,255,.14);
    border:1px solid rgba(255,255,255,.22);
    border-radius:999px;
    padding:8px 15px;
    font-weight:700;
    font-size:13px;
    backdrop-filter:blur(4px);
  }
  .stats { display:grid; grid-template-columns:repeat(4, minmax(112px, 1fr)); gap:10px; min-width:480px; }
  .stat {
    background:rgba(255,255,255,.12);
    border:1px solid rgba(255,255,255,.18);
    border-radius:16px;
    padding:14px 15px;
    backdrop-filter:blur(5px);
  }
  .stat b { display:block; font-size:27px; line-height:1.05; letter-spacing:-.02em; }
  .stat span { font-size:11.5px; opacity:.85; letter-spacing:.01em; }

  /* TOP PANELS */
  .week-panel {
    display:flex;
    justify-content:space-between;
    gap:16px;
    align-items:center;
    background:var(--card);
    border:1px solid rgba(226,232,240,.9);
    border-radius:var(--radius);
    padding:18px 20px;
    margin-bottom:16px;
    box-shadow:var(--shadow);
  }
  .week-panel > div { min-width:0; }
  .week-panel label { font-size:13px; font-weight:800; color:var(--green); display:inline-flex; align-items:center; gap:7px; }
  .week-note { color:var(--muted); font-size:13px; margin-top:7px; line-height:1.45; }
  .nav-btn, .ghost {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:7px;
    min-height:42px;
    padding:0 16px;
    border-radius:12px;
    border:1px solid #d7e2db;
    background:#fff;
    color:#14532d;
    text-decoration:none;
    font-weight:700;
    font-size:13.5px;
    cursor:pointer;
    transition:all .16s ease;
    white-space:nowrap;
  }
  .nav-btn:hover, .ghost:hover { background:#f0fdf4; border-color:#86efac; transform:translateY(-1px); }
  .pdf-btn { background:#fff7ed; border-color:#fed7aa; color:#9a3412; }
  .pdf-btn:hover { background:#ffedd5; border-color:#fdba74; color:#7c2d12; }

  .doc-import {
    display:flex;
    justify-content:space-between;
    gap:16px;
    align-items:center;
    background:var(--card);
    border:1px solid rgba(226,232,240,.9);
    border-radius:var(--radius);
    padding:18px 20px;
    margin-bottom:16px;
    box-shadow:var(--shadow);
  }
  .doc-import h2 { margin:0; font-size:15.5px; color:var(--green); display:inline-flex; align-items:center; gap:8px; }
  .doc-import-form { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
  .doc-import-form input[type="file"] {
    max-width:340px;
    font-size:13px;
    padding:8px 10px;
    border:1.5px dashed #b7d6c2;
    border-radius:12px;
    background:#f8fbf9;
    color:#334155;
    cursor:pointer;
  }
  .doc-import-form input[type="file"]::file-selector-button {
    border:0;
    border-radius:8px;
    padding:6px 10px;
    margin-right:10px;
    background:#e8f5ee;
    color:#14532d;
    font-weight:700;
    cursor:pointer;
  }
  .doc-import .field-hint { grid-column:1 / -1; margin-top:-4px; }

  /* INPUTS */
  select, input:not([type]), input[type="date"], input[type="text"], textarea {
    border:1px solid #d5dee6;
    border-radius:10px;
    padding:9px 11px;
    font:inherit;
    color:var(--ink);
    background:#fff;
    transition:border-color .15s, box-shadow .15s;
  }
  select:focus, input:focus, textarea:focus {
    outline:none;
    border-color:#22c55e;
    box-shadow:0 0 0 3px rgba(34,197,94,.16);
  }
  select { min-width:280px; min-height:40px; }
  input[type="date"] { min-height:40px; }
  button { border:0; border-radius:11px; padding:10px 16px; font-weight:750; cursor:pointer; font:inherit; transition:all .16s ease; }
  .primary {
    background:linear-gradient(135deg, #15803d, #166534);
    color:#fff;
    box-shadow:0 10px 22px rgba(21,128,61,.28);
  }
  .primary:hover { filter:brightness(1.06); transform:translateY(-1px); }
  .secondary { background:#f0fdf4; color:#166534; border:1px solid #bbf7d0; }
  .secondary:hover { background:#dcfce7; border-color:#86efac; }
  .remove { background:#fff; color:#b91c1c; border:1px solid #fecaca; padding:7px 10px; font-size:12.5px; }
  .remove:hover { background:#fef2f2; }

  /* NOTICES / BARS */
  .notice { padding:13px 16px; border-radius:14px; margin-bottom:16px; font-size:14px; line-height:1.45; box-shadow:0 8px 20px rgba(15,23,42,.04); }
  .notice.ok { background:#ecfdf5; border:1px solid #a7f3d0; color:#065f46; }
  .notice.err { background:#fef2f2; border:1px solid #fecaca; color:#991b1b; }
  .notice.info { background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af; }
  .doc-applied-bar {
    display:flex;
    justify-content:space-between;
    gap:12px;
    align-items:center;
    flex-wrap:wrap;
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e40af;
    border-radius:14px;
    padding:12px 16px;
    margin-bottom:16px;
    font-size:14px;
  }
  .doc-applied-bar form { margin:0; }
  .meta { color:var(--muted); font-size:13px; margin:0 0 14px; line-height:1.55; }

  /* MAIN TABLE CARD */
  .card {
    background:var(--card);
    border:1px solid rgba(226,232,240,.95);
    border-radius:var(--radius);
    overflow:hidden;
    box-shadow:var(--shadow);
  }
  .card-head {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    flex-wrap:wrap;
    padding:16px 20px;
    border-bottom:1px solid var(--line);
    background:#fff;
  }
  .card-head h2 { margin:0; font-size:15.5px; color:var(--green); display:inline-flex; align-items:center; gap:8px; }
  .card-head .week-note { margin-top:3px; font-size:12.5px; }
  .card-head .count-chip { border:1px solid #d7e8dd; background:#f8fbf9; color:#14532d; border-radius:999px; padding:5px 12px; font-size:12px; font-weight:800; white-space:nowrap; }
  .head-right { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
  .order-legend { display:inline-flex; align-items:center; gap:5px; font-size:11px; color:#64748b; }
  .order-legend > i { font-size:10px; color:#94a3b8; }
  .legend-chip { display:inline-flex; align-items:center; gap:4px; font-weight:800; padding:3px 8px; border-radius:999px; border:1px solid transparent; font-size:10.5px; text-transform:uppercase; letter-spacing:.03em; }
  .legend-chip.yes { background:#dcfce7; color:#166534; border-color:#bbf7d0; }
  .legend-chip.no { background:#ffedd5; color:#9a3412; border-color:#fed7aa; }
  .legend-chip.unset { background:#f1f5f9; color:#475569; border-color:#e2e8f0; }
  .table-wrap { overflow:auto; max-height:none; }
  table { width:100%; border-collapse:separate; border-spacing:0; min-width:1020px; }
  th, td { padding:13px 12px; text-align:left; vertical-align:top; border-bottom:1px solid #edf2ef; }
  th {
    position:sticky;
    top:0;
    z-index:2;
    background:#f2f8f4;
    color:#14532d;
    font-size:11px;
    letter-spacing:.05em;
    text-transform:uppercase;
    border-bottom:1px solid #d7e8dd;
    white-space:nowrap;
  }
  tbody tr:hover td { background:#fbfefc; }
  td.no { width:58px; }
  .num {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    width:32px;
    height:32px;
    border-radius:10px;
    background:#ecfdf5;
    color:#166534;
    font-weight:800;
    font-size:13px;
  }
  td input, td textarea { width:100%; background:#fcfdfc; }
  td textarea { min-height:66px; resize:vertical; line-height:1.45; overflow-y:hidden; }
  .portal-name { font-weight:800; color:#14532d; }
  .focus-cell { border-left:4px solid transparent; }
  .focus-yes { border-left-color:#22c55e; background:#f4fcf6 !important; }
  .focus-no { border-left-color:#f59e0b; background:#fffdf5 !important; }
  .pill {
    display:inline-block;
    border-radius:999px;
    padding:3px 10px;
    font-size:10.5px;
    font-weight:800;
    letter-spacing:.04em;
    margin-bottom:6px;
    text-transform:uppercase;
  }
  .pill.yes { background:#dcfce7; color:#166534; }
  .pill.no { background:#ffedd5; color:#9a3412; }
  .pill.unset { background:#f1f5f9; color:#475569; }

  /* STATUS SECTIONS + STAFF GROUPS */
  tr.status-section-row td { padding:13px 14px; border:0; font-weight:800; }
  tr.status-section-row.status-section-yes td { background:linear-gradient(90deg, #14532d, #15803d); color:#fff; }
  tr.status-section-row.status-section-no td { background:linear-gradient(90deg, #9a3412, #c2410c); color:#fff; }
  tr.status-section-row.status-section-unset td { background:linear-gradient(90deg, #475569, #64748b); color:#fff; }
  .status-section-title { display:inline-flex; align-items:center; gap:8px; font-size:14.5px; letter-spacing:.01em; }
  .status-section-meta { margin-left:10px; font-size:11px; font-weight:700; background:rgba(255,255,255,.16); border:1px solid rgba(255,255,255,.24); border-radius:999px; padding:3px 10px; white-space:nowrap; }
  tr.person-group-row td {
    background:linear-gradient(90deg, #e9f9ef 0%, #f6fcf8 100%);
    border-top:2px solid #86efac;
    border-bottom:1px solid #c7ebd3;
    padding:12px 14px;
    color:#14532d;
  }
  tr.person-group-row:first-child td { border-top:0; }
  .group-person { display:inline-flex; align-items:center; gap:8px; font-weight:800; font-size:14.5px; letter-spacing:-.01em; }
  .group-person i { width:28px; height:28px; border-radius:9px; background:#fff; border:1px solid #bbf7d0; display:inline-flex; align-items:center; justify-content:center; color:#15803d; font-size:14px; }
  .group-meta { margin-left:10px; font-size:11.5px; font-weight:700; color:#166534; background:#dcfce7; border:1px solid #bbf7d0; border-radius:999px; padding:3px 10px; white-space:nowrap; }
  .group-meta-chips { display:inline-flex; flex-wrap:wrap; gap:5px; margin-left:9px; vertical-align:middle; }
  .group-meta-chip { display:inline-block; font-size:11px; font-weight:800; border-radius:999px; padding:2px 9px; border:1px solid transparent; white-space:nowrap; }
  .group-meta-chip.total { background:#fff; color:#14532d; border-color:#bbf7d0; }
  .group-meta-chip.yes { background:#dcfce7; color:#166534; border-color:#86efac; }
  .group-meta-chip.no { background:#ffedd5; color:#9a3412; border-color:#fdba74; }
  .group-meta-chip.unset { background:#f1f5f9; color:#475569; border-color:#cbd5e1; }

  /* ACTIONS */
  .actions {
    position:sticky;
    bottom:0;
    display:flex;
    gap:12px;
    align-items:center;
    justify-content:space-between;
    flex-wrap:wrap;
    padding:15px 18px;
    border-top:1px solid var(--line);
    background:rgba(255,255,255,.94);
    backdrop-filter:blur(8px);
    z-index:3;
  }
  .actions .group { display:flex; gap:10px; flex-wrap:wrap; }
  .actions .secondary { border-style:dashed; background:#f8fbf9; }

  /* CHANGES */
  .changes {
    white-space:pre-line;
    background:#fff;
    border:1px solid var(--line);
    border-radius:18px;
    padding:18px 20px;
    margin-top:18px;
    box-shadow:var(--shadow);
    font-size:13.5px;
    line-height:1.55;
    color:#334155;
  }
  .changes h2 { margin:0 0 8px; font-size:15px; color:var(--green); display:flex; align-items:center; gap:8px; }
  .empty { padding:40px; text-align:center; color:var(--muted); }

  /* CELLS + SELECT2 */
  td.person-cell { min-width:230px; width:240px; }
  .person-cell .select2-container { width:100% !important; }
  .person-cell .select2-container--default .select2-selection--multiple,
  .institution-cell .select2-container--default .select2-selection--multiple {
    min-height:42px;
    border:1px solid #d5dee6;
    border-radius:10px;
    background:#fcfdfc;
    padding:3px 6px;
  }
  .person-cell .select2-container--default.select2-container--focus .select2-selection--multiple,
  .person-cell .select2-container--default.select2-container--open .select2-selection--multiple,
  .institution-cell .select2-container--default.select2-container--focus .select2-selection--multiple,
  .institution-cell .select2-container--default.select2-container--open .select2-selection--multiple {
    border-color:#22c55e;
    box-shadow:0 0 0 3px rgba(34,197,94,.16);
  }
  .person-cell .select2-container--default .select2-selection--multiple .select2-selection__choice {
    background:#ecfdf5;
    border:1px solid #bbf7d0;
    color:#14532d;
    border-radius:999px;
    padding:2px 8px 2px 22px;
    margin-top:4px;
    font-size:12.5px;
  }
  .person-cell .select2-container--default .select2-selection--multiple .select2-selection__choice__remove { color:#166534; border:0; margin-right:4px; }
  .person-cell .select2-container--default .select2-search--inline .select2-search__field { margin-top:7px; font-family:inherit; }
  .select2-container--default .select2-results__option--highlighted.select2-results__option--selectable { background:#15803d; }
  .select2-dropdown { border-color:#bbf7d0; border-radius:12px; overflow:hidden; z-index:3000; box-shadow:0 16px 34px rgba(15,23,42,.12); }
  .person-saved { margin-top:6px; color:#64748b; font-size:12px; line-height:1.35; }
  td.institution-cell { min-width:260px; width:280px; }
  td.portal-cell { min-width:230px; width:250px; }
  .portal-cell .select2-container { width:100% !important; }
  .portal-cell .select2-container--default .select2-selection--single {
    min-height:42px;
    border:1px solid #d5dee6;
    border-radius:10px;
    background:#fcfdfc;
    display:flex;
    align-items:center;
  }
  .portal-cell .select2-container--default .select2-selection--single .select2-selection__rendered { color:#0f172a; line-height:40px; padding-left:11px; }
  .portal-cell .select2-container--default .select2-selection--single .select2-selection__arrow { height:40px; }
  .portal-cell .select2-container--default.select2-container--open .select2-selection--single,
  .portal-cell .select2-container--default.select2-container--focus .select2-selection--single {
    border-color:#22c55e;
    box-shadow:0 0 0 3px rgba(34,197,94,.16);
  }
  .institution-cell .select2-container { width:100% !important; }
  .institution-cell .select2-container--default .select2-selection--multiple .select2-selection__choice {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e3a8a;
    border-radius:8px;
    padding:2px 8px 2px 22px;
    margin-top:4px;
    font-size:12.5px;
    white-space:normal;
  }
  .institution-cell .select2-container--default .select2-selection--multiple .select2-selection__choice__remove { color:#1d4ed8; border:0; margin-right:4px; }
  .field-hint { margin-top:6px; color:#64748b; font-size:12px; line-height:1.35; }
  .manual-college { display:flex; gap:6px; margin-top:8px; }
  .manual-college input { flex:1; min-width:0; font-size:12.5px; padding:7px 9px; }
  .manual-college-add { padding:7px 10px; font-size:12.5px; }

  /* MODALS + PROGRESS */
  .doc-modal-backdrop {
    position:fixed;
    inset:0;
    z-index:4000;
    background:rgba(15,23,42,.58);
    backdrop-filter:blur(5px);
    display:flex;
    align-items:center;
    justify-content:center;
    padding:22px;
    animation:docFadeIn .16s ease-out;
  }
  .doc-modal {
    background:#fff;
    border-radius:22px;
    width:min(1140px, 96vw);
    max-height:92vh;
    display:flex;
    flex-direction:column;
    overflow:hidden;
    box-shadow:0 30px 90px rgba(15,23,42,.38);
    border:1px solid rgba(255,255,255,.6);
    animation:docPopIn .18s ease-out;
  }
  .doc-modal-head {
    display:flex;
    justify-content:space-between;
    gap:14px;
    align-items:flex-start;
    flex-wrap:wrap;
    padding:20px 22px 16px;
    border-bottom:1px solid var(--line);
    background:linear-gradient(180deg, #f4fbf6, #fff);
  }
  .doc-modal-head h2 { margin:0; font-size:19px; color:var(--green); display:flex; align-items:center; gap:8px; }
  .doc-modal-sub { margin:5px 0 0; color:var(--muted); font-size:13px; }
  .doc-modal-stats { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
  .preview-stat { border:1px solid #dbe7df; background:#f8fbf9; border-radius:999px; padding:5px 11px; font-size:12px; font-weight:700; color:#14532d; }
  .doc-modal-body { padding:16px 22px; overflow:auto; flex:1; min-height:0; }
  .doc-modal-foot { display:flex; justify-content:flex-end; gap:12px; flex-wrap:wrap; align-items:center; padding:15px 22px; border-top:1px solid var(--line); background:#fff; }
  .doc-modal-actions { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
  .doc-modal-actions form { margin:0; }
  .doc-modal-close {
    background:#f8fafc;
    border:1px solid #e2e8f0;
    color:#475569;
    width:36px;
    height:36px;
    border-radius:10px;
    padding:0;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    font-size:17px;
  }
  .doc-modal-close:hover { background:#fef2f2; border-color:#fecaca; color:#b91c1c; transform:none; }
  .preview-table-wrap { overflow:auto; max-height:calc(92vh - 270px); border:1px solid #e2e8f0; border-radius:14px; }
  .preview-table { width:100%; border-collapse:collapse; min-width:920px; font-size:13px; }
  .preview-table th { position:sticky; top:0; background:#f2f8f4; color:#14532d; text-align:left; padding:10px 11px; border-bottom:1px solid #d7e8dd; font-size:10.5px; letter-spacing:.05em; z-index:1; }
  .preview-table td { padding:10px 11px; border-bottom:1px solid #edf2ef; vertical-align:top; line-height:1.45; }
  .preview-table tr:last-child td { border-bottom:0; }
  .preview-portal { font-weight:800; color:#14532d; }
  .preview-focus-text { margin-top:3px; color:#475569; font-size:12px; }

  .doc-progress-backdrop {
    position:fixed;
    inset:0;
    z-index:4200;
    background:rgba(15,23,42,.6);
    backdrop-filter:blur(6px);
    display:flex;
    align-items:center;
    justify-content:center;
    padding:22px;
    animation:docFadeIn .15s ease-out;
  }
  .doc-progress-backdrop[hidden] { display:none; }
  .doc-progress-card {
    width:min(560px, 94vw);
    background:#fff;
    border-radius:22px;
    padding:26px 26px 24px;
    box-shadow:0 30px 90px rgba(15,23,42,.42);
    border:1px solid rgba(255,255,255,.6);
    animation:docPopIn .18s ease-out;
  }
  .doc-progress-top { display:flex; gap:14px; align-items:flex-start; margin-bottom:17px; }
  .doc-progress-icon {
    width:50px;
    height:50px;
    border-radius:15px;
    background:linear-gradient(135deg,#dcfce7,#ecfdf5);
    color:#15803d;
    border:1px solid #bbf7d0;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:24px;
    flex:0 0 50px;
  }
  .doc-progress-icon i { animation:docSpin 1.8s linear infinite; display:inline-block; }
  .doc-progress-card h2 { margin:0 0 4px; font-size:19px; color:#14532d; }
  .doc-progress-file { font-size:13px; color:#64748b; word-break:break-word; }
  .doc-progress-bar-outer { height:12px; border-radius:999px; background:#e8f1ec; overflow:hidden; margin-bottom:10px; }
  .doc-progress-bar-fill {
    height:100%;
    width:0%;
    border-radius:999px;
    background:linear-gradient(90deg, #15803d, #22c55e, #16a34a);
    background-size:200% 100%;
    transition:width .35s ease;
    animation:docShimmer 1.6s linear infinite;
  }
  .doc-progress-meta { display:flex; justify-content:space-between; gap:12px; align-items:center; font-size:13px; color:#334155; }
  .doc-progress-pct { font-weight:800; color:#14532d; font-variant-numeric:tabular-nums; }
  .doc-progress-stage { min-height:18px; }
  .doc-progress-note { margin-top:10px; font-size:12px; color:#64748b; }
  .doc-progress-error {
    display:none;
    margin-top:12px;
    padding:11px 13px;
    border-radius:11px;
    background:#fef2f2;
    border:1px solid #fecaca;
    color:#991b1b;
    font-size:13px;
    line-height:1.45;
  }
  .doc-progress-card.is-error .doc-progress-error { display:block; }
  .doc-progress-card.is-error .doc-progress-bar-outer { display:none; }
  .doc-progress-card.is-error .doc-progress-icon i { animation:none; }
  .doc-progress-actions { display:none; margin-top:14px; text-align:right; }
  .doc-progress-card.is-error .doc-progress-actions { display:block; }
  @keyframes docFadeIn { from { opacity:0; } to { opacity:1; } }
  @keyframes docPopIn { from { opacity:0; transform:translateY(8px) scale(.985); } to { opacity:1; transform:none; } }
  @keyframes docSpin { to { transform:rotate(360deg); } }
  @keyframes docShimmer { from { background-position:200% 0; } to { background-position:-200% 0; } }

  @media (max-width:980px) {
    .hero { flex-direction:column; align-items:flex-start; gap:18px; }
    .stats { min-width:0; width:100%; grid-template-columns:repeat(2, minmax(0, 1fr)); }
    .week-panel, .doc-import { flex-direction:column; align-items:stretch; }
    .week-panel .pdf-btn { align-self:flex-start; }
  }
  @media (max-width:700px) {
    .hero h1 { font-size:24px; }
    .hero { padding:24px 20px; border-radius:20px; }
    .wrap { padding:16px 12px 44px; }
    select { min-width:0; width:100%; }
    .doc-import-form { width:100%; }
    .doc-import-form input[type="file"] { max-width:100%; width:100%; }
    .doc-modal-backdrop, .doc-progress-backdrop { padding:10px; }
    .doc-modal { max-height:96vh; border-radius:16px; }
    .doc-modal-head { padding:14px; }
    .doc-modal-body { padding:12px; }
    .doc-modal-foot { padding:12px; }
    .preview-table-wrap { max-height:calc(96vh - 250px); }
  }
</style>
</head>
<body>
<div class="wrap">
  <div class="hero">
    <div>
      <div class="eyebrow">Study Abroad · Weekly plan</div>
      <h1>Weekly focus Study Application Platforms</h1>
      <p>Study Application Platforms or Channels — Canadian institutions and the portals used to apply to them.</p>
      <div class="week-badge"><i class="bi bi-calendar-week"></i> <?= pcvc_wfsp_h($weekLabel) ?> · Current week</div>
    </div>
    <div class="stats">
      <div class="stat"><b><?= count($rows) ?></b><span>Platforms</span></div>
      <div class="stat"><b><?= $yesCount ?></b><span>Focused: Yes</span></div>
      <div class="stat"><b><?= $noCount ?></b><span>Focused: No</span></div>
      <div class="stat"><b><?= $unsetCount ?></b><span>Not set</span></div>
    </div>
  </div>

  <div class="week-panel">
    <div>
      <label style="font-size:13px;font-weight:700;color:var(--green)"><i class="bi bi-calendar3"></i> <?= pcvc_wfsp_h($weekLabel) ?> · Current week</label>
      <div class="week-note">
        One weekly plan is kept at all times. Update this same list<?= $canEdit ? ' and save it' : '' ?>; it stays the single active plan week after week.
      </div>
    </div>
    <a class="nav-btn pdf-btn" href="weekly-focus-study-application-platforms-pdf.php?week=<?= pcvc_wfsp_h($currentWeek) ?>" target="_blank" rel="noopener" title="Preview and print report"><i class="bi bi-printer"></i> Print Report</a>
  </div>

  <?php if ($canEdit): ?>
    <div class="doc-import">
      <div>
        <h2><i class="bi bi-file-earmark-arrow-up"></i> Update list from document</h2>
      </div>
      <form method="post" enctype="multipart/form-data" class="doc-import-form" id="docImportForm">
        <input type="hidden" name="csrf" value="<?= pcvc_wfsp_h($csrf) ?>">
        <input type="hidden" name="week_start" value="<?= pcvc_wfsp_h($currentWeek) ?>">
        <input type="hidden" name="action" value="analyze_document">
        <input type="file" name="document" id="docImportFile" accept=".docx,.pdf,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
        <button type="submit" class="secondary" id="docImportBtn"><i class="bi bi-stars"></i> Analyze document</button>
      </form>
    </div>
  <?php endif; ?>

  <?php if ($canEdit && $preview !== null):
      $previewRows = $preview['rows'];
      $previewYes = 0;
      $previewNo = 0;
      $previewUnset = 0;
      foreach ($previewRows as $pr) {
          $rank = pcvc_wfsp_focus_rank((string) ($pr['focused_this_week'] ?? ''));
          if ($rank === 0) {
              $previewYes++;
          } elseif ($rank === 1) {
              $previewNo++;
          } else {
              $previewUnset++;
          }
      }
  ?>
    <div class="doc-modal-backdrop" id="docPreviewModal" role="dialog" aria-modal="true" aria-labelledby="docPreviewTitle">
      <div class="doc-modal" role="document">
        <div class="doc-modal-head">
          <div>
            <h2 id="docPreviewTitle"><i class="bi bi-file-earmark-check"></i> Extracted preview</h2>
            <p class="doc-modal-sub">From <strong><?= pcvc_wfsp_h((string) ($preview['file'] ?? 'document')) ?></strong></p>
          </div>
          <div class="doc-modal-stats">
            <span class="preview-stat"><?= count($previewRows) ?> platforms</span>
            <span class="preview-stat">Yes <?= $previewYes ?></span>
            <span class="preview-stat">No <?= $previewNo ?></span>
            <span class="preview-stat">Not set <?= $previewUnset ?></span>
            <form method="post" style="margin:0">
              <input type="hidden" name="csrf" value="<?= pcvc_wfsp_h($csrf) ?>">
              <input type="hidden" name="week_start" value="<?= pcvc_wfsp_h($currentWeek) ?>">
              <input type="hidden" name="action" value="discard_import">
              <button type="submit" class="doc-modal-close" title="Close preview" aria-label="Close preview"><i class="bi bi-x-lg"></i></button>
            </form>
          </div>
        </div>
        <div class="doc-modal-body">
          <div class="preview-table-wrap">
            <table class="preview-table">
              <thead>
                <tr>
                  <th style="width:44px">No.</th>
                  <th>Application Portal / Channel</th>
                  <th>Institution(s)</th>
                  <th>Person In Charge</th>
                  <th>Focused this week (Yes/No)</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($previewRows as $i => $pr):
                    $pf = trim((string) ($pr['focused_this_week'] ?? ''));
                    $rank = pcvc_wfsp_focus_rank($pf);
                    $pillClass = $rank === 0 ? 'yes' : ($rank === 1 ? 'no' : 'unset');
                    $pillText = $rank === 0 ? 'Yes' : ($rank === 1 ? 'No' : 'Not set');
                    $detail = trim((string) preg_replace('/^\s*(yes|no)\s*/i', '', $pf));
                    $detail = trim($detail, "() \t\n\r");
                ?>
                  <tr>
                    <td><?= $i + 1 ?></td>
                    <td class="preview-portal"><?= pcvc_wfsp_h((string) ($pr['portal_channel'] ?? '')) ?></td>
                    <td><?= nl2br(pcvc_wfsp_h((string) ($pr['institutions'] ?? ''))) ?></td>
                    <td><?= nl2br(pcvc_wfsp_h((string) ($pr['person_in_charge'] ?? ''))) ?></td>
                    <td>
                      <span class="pill <?= $pillClass ?>"><?= $pillText ?></span>
                      <?php if ($detail !== ''): ?><div class="preview-focus-text"><?= nl2br(pcvc_wfsp_h($detail)) ?></div><?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <div class="doc-modal-foot">
          <div class="doc-modal-actions" style="margin-left:auto">
            <form method="post">
              <input type="hidden" name="csrf" value="<?= pcvc_wfsp_h($csrf) ?>">
              <input type="hidden" name="week_start" value="<?= pcvc_wfsp_h($currentWeek) ?>">
              <input type="hidden" name="action" value="apply_import">
              <button type="submit" class="primary"><i class="bi bi-check2-circle"></i> Apply to list</button>
            </form>
            <form method="post">
              <input type="hidden" name="csrf" value="<?= pcvc_wfsp_h($csrf) ?>">
              <input type="hidden" name="week_start" value="<?= pcvc_wfsp_h($currentWeek) ?>">
              <input type="hidden" name="action" value="discard_import">
              <button type="submit" class="secondary"><i class="bi bi-x-circle"></i> Discard preview</button>
            </form>
          </div>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($canEdit): ?>
    <div class="doc-progress-backdrop" id="docProgressOverlay" hidden role="dialog" aria-modal="true" aria-labelledby="docProgressTitle">
      <div class="doc-progress-card" id="docProgressCard">
        <div class="doc-progress-top">
          <div class="doc-progress-icon"><i class="bi bi-stars"></i></div>
          <div>
            <h2 id="docProgressTitle">Analyzing document</h2>
            <div class="doc-progress-file" id="docProgressFile"></div>
          </div>
        </div>
        <div class="doc-progress-bar-outer"><div class="doc-progress-bar-fill" id="docProgressFill"></div></div>
        <div class="doc-progress-meta">
          <span class="doc-progress-stage" id="docProgressStage">Starting analysis...</span>
          <span class="doc-progress-pct" id="docProgressPct">0%</span>
        </div>
        <div class="doc-progress-note" id="docProgressNote">Gemini is reading the uploaded document. Please keep this window open.</div>
        <div class="doc-progress-error" id="docProgressError"></div>
        <div class="doc-progress-actions"><button type="button" class="secondary" id="docProgressClose">Close</button></div>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($notice !== ''): ?>
    <div class="notice <?= $noticeType === 'err' ? 'err' : 'ok' ?>"><?= pcvc_wfsp_h($notice) ?></div>
  <?php endif; ?>

  <?php if ($canEdit && $applied !== null): ?>
    <div class="doc-applied-bar">
      <span><i class="bi bi-pencil-square"></i> Editing extracted list from <strong><?= pcvc_wfsp_h((string) ($applied['file'] ?? 'document')) ?></strong> — not saved to the database yet.</span>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= pcvc_wfsp_h($csrf) ?>">
        <input type="hidden" name="week_start" value="<?= pcvc_wfsp_h($currentWeek) ?>">
        <input type="hidden" name="action" value="discard_import">
        <button type="submit" class="secondary" style="padding:6px 10px;font-size:13px"><i class="bi bi-x-circle"></i> Discard extracted rows</button>
      </form>
    </div>
  <?php endif; ?>

  <p class="meta">
    Portals and Partner Institutions.
    <?php if ($canEdit): ?>
      The superadmin updates this list. Saving changes notifies the other staff by WhatsApp and email.
    <?php else: ?>
      This list is updated by the superadmin. You can view the weekly focus here.
    <?php endif; ?>
    <?php if ($last && $weekSaved): ?>
      <br>Last updated by <?= pcvc_wfsp_h((string) $last['updated_by_name']) ?> on <?= pcvc_wfsp_h((string) $last['created_at']) ?>.
    <?php endif; ?>
  </p>

  <form method="post" id="focusForm">
    <input type="hidden" name="csrf" value="<?= pcvc_wfsp_h($csrf) ?>">
    <input type="hidden" name="week_start" value="<?= pcvc_wfsp_h($currentWeek) ?>">
    <div class="card">
      <div class="card-head">
        <div>
          <h2><i class="bi bi-grid-3x3-gap"></i> Platforms by Person In Charge</h2>
          <div class="week-note">Staff groups and rows ordered by priority</div>
        </div>
        <div class="head-right">
          <div class="order-legend" title="Priority order">
            <span class="legend-chip yes"><i class="bi bi-check2-circle"></i> Yes</span>
            <i class="bi bi-arrow-right"></i>
            <span class="legend-chip no"><i class="bi bi-dash-circle"></i> No</span>
            <i class="bi bi-arrow-right"></i>
            <span class="legend-chip unset"><i class="bi bi-circle"></i> Not set</span>
          </div>
          <span class="count-chip"><?= count($rows) ?> platform<?= count($rows) === 1 ? '' : 's' ?></span>
        </div>
      </div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>No.</th>
              <th>Application Portal / Channel</th>
              <th>Institution(s)</th>
              <th>Person In Charge</th>
              <th>Focused this week (Yes/No)</th>
              <?php if ($canEdit): ?><th></th><?php endif; ?>
            </tr>
          </thead>
          <tbody id="focusRows">
          <?php if ($rows === []): ?>
            <tr><td colspan="<?= $canEdit ? 6 : 5 ?>" class="empty">No platforms for this week yet.<?= $canEdit ? ' Use <strong>Add platform</strong> below to add one.' : '' ?></td></tr>
          <?php else: ?>
            <?php $displayNo = 0; ?>
            <?php foreach (pcvc_wfsp_group_rows_by_status_person($rows) as $section): ?>
              <tr class="status-section-row status-section-<?= $section['rank'] === 0 ? 'yes' : ($section['rank'] === 1 ? 'no' : 'unset') ?>">
                <td colspan="<?= $canEdit ? 6 : 5 ?>">
                  <span class="status-section-title">
                    <i class="bi <?= $section['rank'] === 0 ? 'bi-check-circle-fill' : ($section['rank'] === 1 ? 'bi-dash-circle-fill' : 'bi-circle') ?>"></i>
                    <?= pcvc_wfsp_h($section['label']) ?>
                  </span>
                  <span class="status-section-meta"><?= (int) $section['platforms'] ?> platform<?= (int) $section['platforms'] === 1 ? '' : 's' ?> · <?= count($section['groups']) ?> staff</span>
                </td>
              </tr>
              <?php foreach ($section['groups'] as $group): ?>
              <tr class="person-group-row">
                <td colspan="<?= $canEdit ? 6 : 5 ?>">
                  <span class="group-person"><i class="bi bi-person-badge"></i> <?= pcvc_wfsp_h($group['person']) ?></span>
                  <span class="group-meta-chips">
                    <span class="group-meta-chip total"><?= count($group['rows']) ?> platform<?= count($group['rows']) === 1 ? '' : 's' ?></span>
                  </span>
                </td>
              </tr>
              <?php foreach ($group['rows'] as $i => $row):
                  $displayNo++;
                  $focus = (string) $row['focused_this_week'];
                  $focusClass = '';
                  $pill = 'unset';
                  $pillText = 'Not set';
                  $trimFocus = strtolower(ltrim($focus));
                  if (str_starts_with($trimFocus, 'yes')) {
                      $focusClass = 'focus-yes';
                      $pill = 'yes';
                      $pillText = 'Yes';
                  } elseif (str_starts_with($trimFocus, 'no')) {
                      $focusClass = 'focus-no';
                      $pill = 'no';
                      $pillText = 'No';
                  }
              ?>
                <tr>
                  <td class="no"><span class="num row-no"><?= $displayNo ?></span></td>
                  <td class="portal-cell">
                    <?php if ($canEdit): ?>
                      <?= $portalSelectHtml($i, (string) $row['portal_channel']) ?>
                    <?php else: ?>
                      <span class="portal-name"><?= pcvc_wfsp_h((string) $row['portal_channel']) ?></span>
                    <?php endif; ?>
                  </td>
                  <td class="institution-cell">
                    <?php if ($canEdit): ?>
                      <?= $institutionSelectHtml($i, (string) $row['institutions']) ?>
                    <?php else: ?>
                      <?= nl2br(pcvc_wfsp_h((string) $row['institutions'])) ?>
                    <?php endif; ?>
                  </td>
                  <td class="person-cell">
                    <?php if ($canEdit): ?>
                      <?= $personSelectHtml($i, (string) $row['person_in_charge']) ?>
                    <?php else: ?>
                      <?= pcvc_wfsp_h((string) $row['person_in_charge']) ?>
                    <?php endif; ?>
                  </td>
                  <td class="focus-cell <?= $focusClass ?>">
                    <span class="pill <?= $pill ?>"><?= $pillText ?></span>
                    <?php if ($canEdit): ?>
                      <textarea name="focused_this_week[<?= $i ?>]"><?= pcvc_wfsp_h($focus) ?></textarea>
                    <?php else: ?>
                      <div><?= nl2br(pcvc_wfsp_h($focus)) ?></div>
                    <?php endif; ?>
                  </td>
                  <?php if ($canEdit): ?>
                    <td><button type="button" class="remove" onclick="removeRow(this)"><i class="bi bi-trash"></i> Remove</button></td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>
              <?php endforeach; ?>
            <?php endforeach; ?>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($canEdit): ?>
        <div class="actions">
          <div class="group">
            <button type="button" class="secondary" onclick="addRow()"><i class="bi bi-plus-lg"></i> Add platform</button>
          </div>
          <div class="group">
            <button type="submit" class="primary"><i class="bi bi-send"></i> Save weekly plan and notify staff</button>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </form>

  <?php if ($last && $weekSaved && trim((string) $last['change_summary']) !== ''): ?>
    <div class="changes">
      <h2><i class="bi bi-clock-history"></i> Latest update for <?= pcvc_wfsp_h($weekLabel) ?></h2>
      <?= pcvc_wfsp_h((string) $last['change_summary']) ?>
    </div>
  <?php endif; ?>
</div>

<?php if ($canEdit): ?>
<template id="rowTemplate">
  <tr>
    <td class="no"><span class="num row-no"></span></td>
    <td class="portal-cell"><?= $portalSelectHtml('__INDEX__', '') ?></td>
    <td class="institution-cell"><?= $institutionSelectHtml('__INDEX__', '') ?></td>
    <td class="person-cell"><?= $personSelectHtml('__INDEX__', '') ?></td>
    <td class="focus-cell"><textarea name="focused_this_week[__INDEX__]" placeholder="Yes / No"></textarea></td>
    <td><button type="button" class="remove" onclick="removeRow(this)"><i class="bi bi-trash"></i> Remove</button></td>
  </tr>
</template>
<script>
function renumber() {
  document.querySelectorAll('#focusRows .row-no').forEach(function (cell, i) { cell.textContent = String(i + 1); });
}
var nextPersonIndex = <?= count($rows) + 1000 ?>;
function initPersonSelect(select) {
  if (!window.jQuery || !jQuery.fn.select2 || !select) return;
  var $select = jQuery(select);
  if ($select.hasClass('select2-hidden-accessible')) return;
  $select.select2({
    placeholder: 'Select staff',
    allowClear: true,
    width: '100%',
    closeOnSelect: false,
    dropdownParent: jQuery(document.body)
  });
  $select.on('change', function () {
    var changed = this.closest('td').querySelector('.person-changed');
    if (changed && this.dataset.ready === '1') changed.value = '1';
    var note = this.closest('td').querySelector('.person-saved');
    if (note && this.dataset.ready === '1') note.remove();
  });
  select.dataset.ready = '1';
}
function initAllPersonSelects() {
  document.querySelectorAll('#focusRows .person-select').forEach(initPersonSelect);
}
function markInstitutionChanged(select) {
  var changed = select.closest('td').querySelector('.institution-changed');
  if (changed) changed.value = '1';
}
function initInstitutionSelect(select) {
  if (!select) return;
  if (window.jQuery) {
    jQuery(select).on('change', function () {
      if (select.dataset.ready === '1') markInstitutionChanged(select);
    });
  } else {
    select.addEventListener('change', function () {
      if (select.dataset.ready === '1') markInstitutionChanged(select);
    });
  }
  if (window.jQuery && jQuery.fn.select2) {
    var $select = jQuery(select);
    if (!$select.hasClass('select2-hidden-accessible')) {
      $select.select2({
        placeholder: 'Select or type a college',
        allowClear: true,
        width: '100%',
        closeOnSelect: false,
        tags: true,
        dropdownParent: jQuery(document.body),
        createTag: function (params) {
          var term = jQuery.trim(params.term);
          if (term === '') return null;
          return { id: term, text: term + ' (add manually)', newTag: true };
        }
      });
    }
  }
  select.dataset.ready = '1';
}
function initAllInstitutionSelects() {
  document.querySelectorAll('#focusRows .institution-select').forEach(initInstitutionSelect);
}
function markPortalChanged(select) {
  var changed = select.closest('td').querySelector('.portal-changed');
  if (changed) changed.value = '1';
}
function initPortalSelect(select) {
  if (!select) return;
  if (window.jQuery) {
    jQuery(select).on('change', function () {
      if (select.dataset.ready === '1') markPortalChanged(select);
    });
  } else {
    select.addEventListener('change', function () {
      if (select.dataset.ready === '1') markPortalChanged(select);
    });
  }
  if (window.jQuery && jQuery.fn.select2) {
    var $select = jQuery(select);
    if (!$select.hasClass('select2-hidden-accessible')) {
      $select.select2({
        placeholder: 'Select portal or channel',
        allowClear: true,
        width: '100%',
        tags: true,
        dropdownParent: jQuery(document.body),
        createTag: function (params) {
          var term = jQuery.trim(params.term);
          if (term === '') return null;
          return { id: term, text: term + ' (add manually)', newTag: true };
        }
      });
    }
  }
  select.dataset.ready = '1';
}
function initAllPortalSelects() {
  document.querySelectorAll('#focusRows .portal-select').forEach(initPortalSelect);
}
function addManualPortal(el) {
  var cell = el.closest('td');
  var input = cell.querySelector('.manual-portal-input');
  var select = cell.querySelector('.portal-select');
  var name = (input.value || '').trim();
  if (!name || !select) {
    if (input) input.focus();
    return;
  }
  var exists = false;
  Array.prototype.forEach.call(select.options, function (opt) {
    opt.selected = false;
    if (opt.value.toLowerCase() === name.toLowerCase()) {
      opt.selected = true;
      exists = true;
    }
  });
  if (!exists) {
    select.add(new Option(name, name, true, true));
  }
  input.value = '';
  if (window.jQuery && jQuery.fn.select2 && jQuery(select).hasClass('select2-hidden-accessible')) {
    jQuery(select).trigger('change');
  }
  markPortalChanged(select);
}
function addManualCollege(el) {
  var cell = el.closest('td');
  var input = cell.querySelector('.manual-college-input');
  var select = cell.querySelector('.institution-select');
  var name = (input.value || '').trim();
  if (!name || !select) {
    if (input) input.focus();
    return;
  }
  var exists = false;
  Array.prototype.forEach.call(select.options, function (opt) {
    if (opt.value.toLowerCase() === name.toLowerCase()) {
      opt.selected = true;
      exists = true;
      name = opt.value;
    }
  });
  if (!exists) {
    var option = new Option(name, name, true, true);
    select.add(option);
  }
  input.value = '';
  markInstitutionChanged(select);
  if (window.jQuery && jQuery.fn.select2 && jQuery(select).hasClass('select2-hidden-accessible')) {
    jQuery(select).trigger('change');
  }
  markInstitutionChanged(select);
}
function toggleCreateFocus() {
  var panel = document.getElementById('createFocusPanel');
  if (!panel) return;
  panel.classList.toggle('open');
  if (panel.classList.contains('open')) {
    var date = document.getElementById('newFocusWeek');
    if (date) date.focus();
  }
}
function addRow() {
  var empty = document.querySelector('#focusRows .empty');
  if (empty) empty.closest('tr').remove();
  var tpl = document.getElementById('rowTemplate');
  var holder = document.createElement('tbody');
  holder.innerHTML = tpl.innerHTML.split('__INDEX__').join(String(nextPersonIndex++));
  var row = holder.querySelector('tr');
  document.getElementById('focusRows').appendChild(row);
  initPersonSelect(row.querySelector('.person-select'));
  initInstitutionSelect(row.querySelector('.institution-select'));
  initPortalSelect(row.querySelector('.portal-select'));
  row.querySelectorAll('textarea').forEach(fitTextarea);
  renumber();
}
function removeRow(btn) {
  var row = btn.closest('tr');
  if (row) {
    row.querySelectorAll('.person-select, .institution-select, .portal-select').forEach(function (select) {
      if (window.jQuery && jQuery.fn.select2 && jQuery(select).hasClass('select2-hidden-accessible')) {
        jQuery(select).select2('destroy');
      }
    });
    row.remove();
  }
  renumber();
}
function fitTextarea(el) {
  el.style.height = 'auto';
  el.style.height = Math.max(64, el.scrollHeight + 2) + 'px';
}
function fitAllTextareas() {
  document.querySelectorAll('#focusRows textarea').forEach(fitTextarea);
}
document.getElementById('focusRows').addEventListener('input', function (e) {
  if (e.target && e.target.tagName === 'TEXTAREA') fitTextarea(e.target);
});
window.addEventListener('load', fitAllTextareas);
fitAllTextareas();
document.getElementById('focusForm').addEventListener('submit', function (e) {
  document.querySelectorAll('#focusRows .manual-college-input').forEach(function (input) {
    if ((input.value || '').trim() !== '') addManualCollege(input);
  });
  document.querySelectorAll('#focusRows .manual-portal-input').forEach(function (input) {
    if ((input.value || '').trim() !== '') addManualPortal(input);
  });
  if (!confirm('Save the weekly plan and notify the other staff by WhatsApp and email?')) {
    e.preventDefault();
  }
});
(function () {
  var previewModal = document.getElementById('docPreviewModal');
  if (previewModal) {
    document.body.style.overflow = 'hidden';
  }
  var docImportForm = document.getElementById('docImportForm');
  var progressOverlay = document.getElementById('docProgressOverlay');
  if (!docImportForm || !progressOverlay) return;

  var progressCard = document.getElementById('docProgressCard');
  var progressFill = document.getElementById('docProgressFill');
  var progressPct = document.getElementById('docProgressPct');
  var progressStage = document.getElementById('docProgressStage');
  var progressFile = document.getElementById('docProgressFile');
  var progressError = document.getElementById('docProgressError');
  var progressTitle = document.getElementById('docProgressTitle');
  var progressNote = document.getElementById('docProgressNote');
  var progressTimer = null;
  var progressValue = 0;
  var finished = false;

  function setProgress(pct, label) {
    var p = Math.max(0, Math.min(100, Math.round(pct)));
    progressFill.style.width = p + '%';
    progressPct.textContent = p + '%';
    if (label) progressStage.textContent = label;
  }
  function stopProgress() {
    if (progressTimer) {
      clearInterval(progressTimer);
      progressTimer = null;
    }
  }
  function startProgress(fileName) {
    finished = false;
    progressValue = 4;
    progressCard.classList.remove('is-error');
    progressTitle.textContent = 'Analyzing document';
    progressFile.textContent = fileName || 'Uploaded document';
    progressError.textContent = '';
    progressNote.style.display = '';
    progressStage.textContent = 'Uploading document...';
    progressPct.textContent = '0%';
    progressFill.style.width = '4%';
    progressOverlay.hidden = false;
    var started = Date.now();
    var stages = [
      { min: 0, text: 'Uploading document...' },
      { min: 12, text: 'Reading file contents...' },
      { min: 25, text: 'Sending to Gemini for analysis...' },
      { min: 40, text: 'Extracting platforms, institutions, people and focus...' },
      { min: 65, text: 'Structuring rows and sorting Yes first...' },
      { min: 85, text: 'Preparing extracted preview...' }
    ];
    progressTimer = setInterval(function () {
      if (finished) return;
      var elapsed = (Date.now() - started) / 1000;
      var target = 94 - 88 * Math.exp(-elapsed / 22);
      progressValue = Math.max(progressValue, Math.min(94, target));
      var label = stages[0].text;
      for (var i = 0; i < stages.length; i++) {
        if (elapsed >= stages[i].min) label = stages[i].text;
      }
      setProgress(progressValue, label);
    }, 200);
  }
  function showProgressError(message) {
    finished = true;
    stopProgress();
    progressCard.classList.add('is-error');
    progressTitle.textContent = 'Analysis failed';
    progressError.textContent = message || 'The document could not be analyzed. Please try again.';
    progressNote.style.display = 'none';
    progressStage.textContent = '';
    progressPct.textContent = '';
    progressFill.style.width = '0%';
  }
  var closeBtn = document.getElementById('docProgressClose');
  if (closeBtn) {
    closeBtn.addEventListener('click', function () {
      progressOverlay.hidden = true;
      var btn = document.getElementById('docImportBtn');
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-stars"></i> Analyze document';
      }
    });
  }

  docImportForm.addEventListener('submit', function (e) {
    if (!window.fetch || !window.FormData) return;
    e.preventDefault();
    var fileInput = document.getElementById('docImportFile');
    if (!fileInput || !fileInput.files || !fileInput.files.length) {
      if (docImportForm.reportValidity) docImportForm.reportValidity();
      return;
    }
    var fileName = fileInput.files[0].name;
    var btn = document.getElementById('docImportBtn');
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Analyzing...';
    }
    startProgress(fileName);
    var formData = new FormData(docImportForm);
    formData.append('ajax', '1');
    fetch(docImportForm.getAttribute('action') || window.location.href, {
      method: 'POST',
      body: formData,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (response) {
      return response.text();
    }).then(function (text) {
      var data = null;
      try {
        data = JSON.parse(text);
      } catch (err) {
        data = null;
      }
      if (!data) {
        showProgressError('Unexpected response from the server. Please try again.');
        return;
      }
      if (!data.ok) {
        showProgressError(data.error || 'The document could not be analyzed. Please try again.');
        return;
      }
      finished = true;
      stopProgress();
      setProgress(100, 'Done — opening extracted preview...');
      progressTitle.textContent = 'Analysis complete';
      progressNote.style.display = 'none';
      window.setTimeout(function () {
        window.location.href = 'weekly-focus-study-application-platforms.php?preview=1';
      }, 450);
    }).catch(function () {
      showProgressError('Network error while analyzing the document. Please try again.');
    });
  });
})();
</script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
initAllPersonSelects();
initAllInstitutionSelects();
initAllPortalSelects();
</script>
<?php endif; ?>
</body>
</html>
