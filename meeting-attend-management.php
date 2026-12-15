<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/meeting_attend.php';
require_once __DIR__ . '/includes/company_branding.php';

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}
pcvc_require_staff_or_superadmin($conn);
meeting_attend_ensure_schema($conn);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$actorId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
$error = '';
$notice = (string) ($_SESSION['meeting_attend_notice'] ?? '');
unset($_SESSION['meeting_attend_notice']);
$editId = (int) ($_GET['edit'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_token'], $token)) {
        $error = 'The form expired. Refresh and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? 'save');
        try {
            if ($action === 'delete') {
                meeting_attend_delete($conn, (int) ($_POST['id'] ?? 0));
                $_SESSION['meeting_attend_notice'] = 'Meeting deleted.';
                header('Location: meeting-attend-management.php');
                exit;
            }
            if ($action === 'remind_now') {
                $meeting = meeting_attend_get($conn, (int) ($_POST['id'] ?? 0));
                if (!$meeting) {
                    throw new RuntimeException('Meeting not found.');
                }
                $sent = meeting_attend_send_meeting_reminders($conn, $meeting, true);
                $_SESSION['meeting_attend_notice'] = 'Reminder sent: '
                    . (int) $sent['emails'] . ' email(s), '
                    . (int) $sent['whatsapp'] . ' WhatsApp message(s).';
                header('Location: meeting-attend-management.php');
                exit;
            }
            if ($action === 'toggle') {
                $id = (int) ($_POST['id'] ?? 0);
                $active = ((string) ($_POST['active'] ?? '0') === '1') ? 1 : 0;
                $st = $conn->prepare('UPDATE meeting_attend_meetings SET active = ? WHERE id = ? LIMIT 1');
                if ($st) {
                    $st->bind_param('ii', $active, $id);
                    $st->execute();
                    $st->close();
                }
                $_SESSION['meeting_attend_notice'] = $active ? 'Reminders resumed.' : 'Reminders paused.';
                header('Location: meeting-attend-management.php');
                exit;
            }
            $adminIds = array_map('intval', (array) ($_POST['attendees'] ?? []));
            $saved = meeting_attend_save(
                $conn,
                $_POST,
                $adminIds,
                $actorId,
                (int) ($_POST['id'] ?? 0)
            );
            if (!$saved['ok']) {
                throw new RuntimeException($saved['error']);
            }
            $meeting = meeting_attend_get($conn, (int) $saved['id']);
            if ($meeting) {
                meeting_attend_send_meeting_reminders($conn, $meeting, true);
            }
            $_SESSION['meeting_attend_notice'] = 'Meeting saved. First reminder sent by email and WhatsApp where possible.';
            header('Location: meeting-attend-management.php');
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $editId = (int) ($_POST['id'] ?? 0);
        }
    }
}

meeting_attend_process_due($conn, false);

$staff = meeting_attend_staff_roster($conn);
$meetings = meeting_attend_list($conn, false);
$editing = $editId > 0 ? meeting_attend_get($conn, $editId) : null;
$selectedAttendees = [];
if ($editing) {
    foreach (meeting_attend_attendees($conn, (int) $editing['id']) as $a) {
        $selectedAttendees[(int) $a['admin_id']] = true;
    }
} elseif ($error !== '' && !empty($_POST['attendees'])) {
    foreach ((array) $_POST['attendees'] as $aid) {
        $selectedAttendees[(int) $aid] = true;
    }
}

$defaultMeetingAt = (new DateTime('now', new DateTimeZone(MEETING_ATTEND_TZ)))
    ->modify('+1 day')->setTime(10, 0)->format('Y-m-d\TH:i');
$formTitle = (string) ($editing['title'] ?? ($_POST['title'] ?? ''));
$formJoin = (string) ($editing['join_url'] ?? ($_POST['join_url'] ?? ''));
$formNotes = (string) ($editing['notes'] ?? ($_POST['notes'] ?? ''));
$formWhen = $defaultMeetingAt;
if ($editing) {
    try {
        $formWhen = (new DateTime((string) $editing['meeting_at'], new DateTimeZone(MEETING_ATTEND_TZ)))->format('Y-m-d\TH:i');
    } catch (Throwable $e) {
        $formWhen = $defaultMeetingAt;
    }
} elseif (!empty($_POST['meeting_at'])) {
    $formWhen = str_replace(' ', 'T', substr((string) $_POST['meeting_at'], 0, 16));
}
$brand = defined('PCVC_BRAND_PRIMARY') ? PCVC_BRAND_PRIMARY : '#15803d';
$company = defined('PCVC_COMPANY_DISPLAY_NAME') ? (string) PCVC_COMPANY_DISPLAY_NAME : 'Parrot Canada';
$selectedCount = count($selectedAttendees);
$staffCount = count($staff);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Meeting Attend Management</title>
<style>
@import url("https://fonts.googleapis.com/css2?family=Sora:wght@500;600;700;800&family=Manrope:wght@500;600;700;800&display=swap");
:root {
  --ink:#10231a;
  --muted:#5b6b63;
  --line:#d5e4db;
  --green:<?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?>;
  --green-deep:#0f5132;
  --soft:#eef7f1;
  --panel:#ffffff;
  --danger:#b42318;
  --shadow:0 18px 40px rgba(16,35,26,.07);
}
* { box-sizing:border-box; }
body {
  margin:0;
  color:var(--ink);
  font-family:Manrope,"Segoe UI",system-ui,sans-serif;
  background:
    radial-gradient(900px 380px at 8% -8%, rgba(21,128,61,.14), transparent 55%),
    radial-gradient(700px 320px at 100% 0%, rgba(15,81,50,.08), transparent 50%),
    linear-gradient(180deg, #f4f8f5 0%, #eef3f0 100%);
  min-height:100vh;
}
.wrap { max-width:1220px; margin:0 auto; padding:24px 18px 56px; }
.hero {
  display:flex; justify-content:space-between; gap:18px; align-items:flex-end;
  margin-bottom:18px; padding:18px 18px 16px;
  border:1px solid rgba(213,228,219,.9); border-radius:22px;
  background:linear-gradient(135deg, rgba(255,255,255,.92), rgba(238,247,241,.88));
  box-shadow:var(--shadow);
}
.hero-kicker {
  display:inline-flex; align-items:center; gap:8px;
  font:800 11px/1 Sora,Manrope,sans-serif; letter-spacing:.08em; text-transform:uppercase;
  color:var(--green-deep); margin-bottom:8px;
}
.hero-kicker i {
  width:8px; height:8px; border-radius:50%; background:var(--green);
  box-shadow:0 0 0 4px rgba(21,128,61,.16);
}
.hero h1 {
  margin:0; font:800 clamp(1.55rem, 2.4vw, 2rem)/1.1 Sora,Manrope,sans-serif;
  letter-spacing:-.045em;
}
.hero p { margin:8px 0 0; color:var(--muted); font-weight:650; font-size:14px; max-width:52ch; }
.hero-actions { display:flex; gap:8px; flex-wrap:wrap; }
.grid { display:grid; grid-template-columns:minmax(0,1.08fr) minmax(0,.92fr); gap:16px; align-items:start; }
.card {
  background:var(--panel); border:1px solid var(--line); border-radius:20px;
  padding:20px; box-shadow:var(--shadow);
}
.card-head { display:flex; justify-content:space-between; gap:12px; align-items:flex-start; margin-bottom:14px; }
.card h2 { margin:0; font:800 1.05rem/1.2 Sora,Manrope,sans-serif; letter-spacing:-.03em; }
.sub { margin:6px 0 0; color:var(--muted); font-size:13px; font-weight:650; }
.stat-pill {
  flex:0 0 auto; background:var(--soft); border:1px solid #c8e6d3; color:var(--green-deep);
  border-radius:999px; padding:7px 12px; font:800 12px Manrope,sans-serif; white-space:nowrap;
}
label.field-label {
  display:block; font-size:11px; font-weight:800; letter-spacing:.04em;
  text-transform:uppercase; color:var(--muted); margin:0 0 7px;
}
input[type="text"],
input[type="url"],
input[type="number"],
input[type="datetime-local"],
input[type="search"],
input:not([type]),
textarea,
.search-input {
  width:100%; border:1px solid var(--line); border-radius:12px; padding:12px 13px;
  font:650 14px Manrope,sans-serif; color:var(--ink); background:#fff;
  transition:border-color .15s ease, box-shadow .15s ease;
}
input[type="text"]:focus,
input[type="url"]:focus,
input[type="number"]:focus,
input[type="datetime-local"]:focus,
input[type="search"]:focus,
input:not([type]):focus,
textarea:focus,
.search-input:focus {
  outline:none; border-color:#86efac; box-shadow:0 0 0 4px rgba(21,128,61,.12);
}
textarea { min-height:88px; resize:vertical; }
.field { margin-bottom:14px; }
.row2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.schedule-card {
  border:1px solid #c8e6d3; border-radius:16px; padding:14px 14px 12px;
  background:linear-gradient(180deg,#f3fbf6,#fff); margin-bottom:14px;
}
.schedule-card h3 {
  margin:0 0 4px; font:800 13px/1.2 Sora,Manrope,sans-serif; letter-spacing:-.02em; color:var(--green-deep);
}
.schedule-card p { margin:0 0 10px; color:var(--muted); font-size:12px; font-weight:650; }
.schedule-list { list-style:none; margin:0; padding:0; display:grid; gap:8px; }
.schedule-list li {
  display:grid; grid-template-columns:auto 1fr; gap:10px; align-items:start;
  padding:8px 10px; border-radius:12px; background:#fff; border:1px solid #e2efe7;
}
.schedule-dot {
  width:10px; height:10px; border-radius:50%; margin-top:4px;
  background:var(--green); box-shadow:0 0 0 4px rgba(21,128,61,.12);
}
.schedule-list strong { display:block; font-size:13px; letter-spacing:-.01em; }
.schedule-list span { display:block; color:var(--muted); font-size:12px; font-weight:650; margin-top:2px; }
.staff-panel {
  border:1px solid var(--line); border-radius:16px; overflow:hidden; background:#fbfefc;
}
.staff-toolbar {
  display:grid; grid-template-columns:1fr auto; gap:8px; align-items:center;
  padding:12px; border-bottom:1px solid var(--line); background:linear-gradient(180deg,#fff,#f7fbf8);
}
.search-wrap { position:relative; }
.search-wrap svg {
  position:absolute; left:12px; top:50%; transform:translateY(-50%);
  width:16px; height:16px; color:#64748b; pointer-events:none;
}
.search-input { padding-left:38px; }
.staff-tools { display:flex; gap:6px; flex-wrap:wrap; justify-content:flex-end; }
.mini-btn {
  border:1px solid var(--line); background:#fff; color:var(--ink); border-radius:9px;
  padding:8px 10px; font:800 11px Manrope,sans-serif; cursor:pointer;
}
.mini-btn:hover { background:var(--soft); }
.selected-bar {
  display:none; gap:8px; flex-wrap:wrap; align-items:center;
  padding:10px 12px; border-bottom:1px solid var(--line); background:#f0fdf4;
}
.selected-bar.show { display:flex; }
.selected-chip {
  display:inline-flex; align-items:center; gap:6px;
  background:#fff; border:1px solid #bbf7d0; color:#166534;
  border-radius:999px; padding:5px 10px; font:800 12px Manrope,sans-serif;
}
.selected-chip button {
  border:0; background:transparent; color:#166534; cursor:pointer;
  font:800 12px Manrope,sans-serif; padding:0; line-height:1;
}
.staff-meta-row {
  display:flex; justify-content:space-between; gap:10px; align-items:center;
  padding:8px 12px; color:var(--muted); font:700 12px Manrope,sans-serif;
  border-bottom:1px solid var(--line); background:#fff;
}
.staff-box { max-height:320px; overflow:auto; padding:6px; }
.staff-item {
  display:flex; gap:12px; align-items:flex-start; padding:10px 10px;
  border-radius:12px; cursor:pointer; border:1px solid transparent;
  transition:background .12s ease, border-color .12s ease;
}
.staff-item:hover { background:#f0fdf4; }
.staff-item.is-checked { background:#ecfdf3; border-color:#bbf7d0; }
.staff-item.is-hidden { display:none; }
.staff-item input { margin-top:3px; width:16px; height:16px; accent-color:var(--green); flex:0 0 auto; }
.staff-avatar {
  width:34px; height:34px; border-radius:10px; flex:0 0 auto;
  display:grid; place-items:center; font:800 12px Sora,Manrope,sans-serif;
  color:#fff; background:linear-gradient(135deg, var(--green), var(--green-deep));
}
.staff-item strong { display:block; font-size:14px; letter-spacing:-.01em; }
.staff-item .detail { display:block; color:var(--muted); font-size:12px; font-weight:650; margin-top:2px; }
.staff-empty {
  display:none; text-align:center; color:var(--muted); font-weight:700;
  padding:22px 12px;
}
.staff-empty.show { display:block; }
.actions { display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; margin-top:16px; }
.btn, button.action {
  border:0; border-radius:11px; padding:11px 15px; font:800 13px Manrope,sans-serif;
  cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:7px;
}
.btn-primary, button.primary { background:var(--green); color:#fff; box-shadow:0 10px 20px rgba(21,128,61,.18); }
.btn-primary:hover, button.primary:hover { filter:brightness(.97); }
.btn-ghost, button.ghost { background:#fff; color:var(--ink); border:1px solid var(--line); }
.btn-danger, button.danger { background:var(--danger); color:#fff; }
.meeting {
  border:1px solid var(--line); border-radius:16px; padding:15px; margin-top:12px;
  background:linear-gradient(180deg,#fcfefd,#fff);
}
.meeting:first-of-type { margin-top:0; }
.meeting h3 { margin:0 0 4px; font:800 15px/1.25 Sora,Manrope,sans-serif; letter-spacing:-.02em; }
.meta { color:var(--muted); font-size:13px; font-weight:650; }
.meta a { color:var(--green-deep); font-weight:800; text-decoration:none; }
.meta a:hover { text-decoration:underline; }
.chips { display:flex; flex-wrap:wrap; gap:6px; margin-top:10px; }
.chip {
  background:var(--soft); border:1px solid #c8e6d3; color:#166534;
  border-radius:999px; padding:5px 10px; font-size:12px; font-weight:800;
}
.badge { display:inline-flex; padding:4px 9px; border-radius:999px; font-size:11px; font-weight:800; }
.badge.on { background:#dcfce7; color:#166534; }
.badge.off { background:#fee2e2; color:#991b1b; }
.flash {
  border-radius:14px; padding:12px 14px; font-weight:750; margin-bottom:14px;
}
.err { background:#fef2f2; color:#991b1b; border:1px solid #fecaca; }
.ok { background:#ecfdf3; color:#166534; border:1px solid #bbf7d0; }
.empty {
  text-align:center; color:var(--muted); font-weight:700; padding:28px 16px;
  border:1px dashed var(--line); border-radius:14px; background:#fafdfb;
}
@media (max-width:980px){
  .grid,.row2,.staff-toolbar { grid-template-columns:1fr; }
  .hero,.card-head { flex-direction:column; align-items:flex-start; }
  .staff-tools { justify-content:flex-start; }
  .wrap { padding:14px 12px 40px; }
  .hero { padding:14px; border-radius:18px; }
  .card { padding:16px; border-radius:18px; }
  .staff-box { max-height:min(52vh, 360px); }
  .actions { justify-content:stretch; }
  .actions .btn, .actions button.action { flex:1 1 auto; justify-content:center; }
  .meeting .actions { flex-direction:column; }
  .meeting .actions form { width:100%; }
  .meeting .actions .btn, .meeting .actions button.action { width:100%; }
}
@media (max-width:560px){
  .hero h1 { font-size:1.4rem; }
  .stat-pill { align-self:flex-start; }
  .schedule-list li { grid-template-columns:auto 1fr; }
}
</style>
</head>
<body>
<div class="wrap">
  <div class="hero">
    <div>
      <div class="hero-kicker"><i></i><?= meeting_attend_h($company) ?> · Kigali time</div>
      <h1>Meeting Attend Management</h1>
      <p>Schedule staff meetings and auto-remind attendees by email and WhatsApp — twice a day from 2 days before, then 1 hour and 10 minutes before start.</p>
    </div>
    <div class="hero-actions">
      <a class="btn btn-primary" href="#meetingForm">+ Create meeting</a>
      <a class="btn btn-ghost" href="francophonie-meeting-invitation.php">Open Meeting Invitation</a>
    </div>
  </div>

  <?php if ($error !== ''): ?><p class="flash err"><?= meeting_attend_h($error) ?></p><?php endif; ?>
  <?php if ($notice !== ''): ?><p class="flash ok"><?= meeting_attend_h($notice) ?></p><?php endif; ?>

  <div class="grid">
    <section class="card">
      <div class="card-head">
        <div>
          <h2><?= $editing ? 'Edit meeting' : 'Create meeting' ?></h2>
          <p class="sub">Smart reminders stop 30 minutes after the meeting starts.</p>
        </div>
        <span class="stat-pill" id="selectedCountPill"><?= (int) $selectedCount ?> selected</span>
      </div>

      <form method="post" id="meetingForm">
        <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <input type="hidden" name="remind_every_minutes" value="120">

        <div class="field">
          <label class="field-label" for="title">Meeting name</label>
          <input id="title" type="text" name="title" required maxlength="220" value="<?= meeting_attend_h($formTitle) ?>" placeholder="e.g. Weekly admissions standup">
        </div>
        <div class="field">
          <label class="field-label" for="meeting_at">Meeting time (Kigali)</label>
          <input id="meeting_at" type="datetime-local" name="meeting_at" required value="<?= meeting_attend_h($formWhen) ?>">
        </div>
        <div class="schedule-card" aria-label="Reminder schedule">
          <h3>Automatic reminder schedule</h3>
          <p>Each attendee is nudged by email and WhatsApp on these slots (Kigali time).</p>
          <ul class="schedule-list">
            <li>
              <span class="schedule-dot" aria-hidden="true"></span>
              <div>
                <strong>Twice a day · 2 days before</strong>
                <span>09:00 and 17:00 on the two calendar days before the meeting</span>
              </div>
            </li>
            <li>
              <span class="schedule-dot" aria-hidden="true"></span>
              <div>
                <strong>1 hour before</strong>
                <span>Final prep nudge sixty minutes before start</span>
              </div>
            </li>
            <li>
              <span class="schedule-dot" aria-hidden="true"></span>
              <div>
                <strong>10 minutes before</strong>
                <span>Last call so people join on time</span>
              </div>
            </li>
          </ul>
        </div>
        <div class="field">
          <label class="field-label" for="join_url">Joining link</label>
          <input id="join_url" name="join_url" type="url" required value="<?= meeting_attend_h($formJoin) ?>" placeholder="https://…">
        </div>
        <div class="field">
          <label class="field-label" for="notes">Notes (optional)</label>
          <textarea id="notes" name="notes" placeholder="Agenda or dial-in details"><?= meeting_attend_h($formNotes) ?></textarea>
        </div>

        <div class="field">
          <label class="field-label">Who should attend</label>
          <div class="staff-panel">
            <div class="staff-toolbar">
              <div class="search-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                  <circle cx="11" cy="11" r="7"></circle>
                  <path d="M20 20l-3.5-3.5"></path>
                </svg>
                <input
                  class="search-input"
                  id="staffSearch"
                  type="search"
                  placeholder="Live search by name, email, or phone…"
                  autocomplete="off"
                  aria-label="Search staff"
                >
              </div>
              <div class="staff-tools">
                <button type="button" class="mini-btn" id="selectVisibleBtn">Select visible</button>
                <button type="button" class="mini-btn" id="clearVisibleBtn">Clear visible</button>
                <button type="button" class="mini-btn" id="clearAllBtn">Clear all</button>
              </div>
            </div>

            <div class="selected-bar<?= $selectedCount > 0 ? ' show' : '' ?>" id="selectedBar"></div>

            <div class="staff-meta-row">
              <span id="staffFilterMeta">Showing <?= (int) $staffCount ?> of <?= (int) $staffCount ?> staff</span>
              <span id="staffSelectedMeta"><?= (int) $selectedCount ?> selected</span>
            </div>

            <div class="staff-box" id="staffBox">
              <?php if ($staff === []): ?>
                <p class="empty" style="margin:8px;border:0">No staff accounts found.</p>
              <?php endif; ?>
              <?php foreach ($staff as $person): ?>
                <?php
                  $pid = (int) $person['id'];
                  $name = (string) $person['name'];
                  $email = (string) ($person['email'] ?: '');
                  $phone = (string) ($person['phone'] ?: '');
                  $checked = isset($selectedAttendees[$pid]);
                  $initials = '';
                  foreach (preg_split('/\s+/', trim($name)) ?: [] as $part) {
                      if ($part !== '') {
                          $initials .= mb_strtoupper(mb_substr($part, 0, 1));
                      }
                      if (mb_strlen($initials) >= 2) {
                          break;
                      }
                  }
                  if ($initials === '') {
                      $initials = 'S';
                  }
                  $haystack = strtolower($name . ' ' . $email . ' ' . $phone);
                ?>
                <label
                  class="staff-item<?= $checked ? ' is-checked' : '' ?>"
                  data-search="<?= meeting_attend_h($haystack) ?>"
                  data-name="<?= meeting_attend_h($name) ?>"
                  data-id="<?= $pid ?>"
                >
                  <input type="checkbox" name="attendees[]" value="<?= $pid ?>" <?= $checked ? 'checked' : '' ?>>
                  <span class="staff-avatar" aria-hidden="true"><?= meeting_attend_h($initials) ?></span>
                  <span>
                    <strong><?= meeting_attend_h($name) ?></strong>
                    <span class="detail"><?= meeting_attend_h($email !== '' ? $email : 'No email') ?> · <?= meeting_attend_h($phone !== '' ? $phone : 'No phone') ?></span>
                  </span>
                </label>
              <?php endforeach; ?>
              <div class="staff-empty" id="staffEmpty">No staff match that search.</div>
            </div>
          </div>
        </div>

        <div class="actions">
          <?php if ($editing): ?>
            <a class="btn btn-ghost" href="meeting-attend-management.php">Cancel edit</a>
          <?php endif; ?>
          <button class="primary action" type="submit"><?= $editing ? 'Save changes & remind' : 'Save & start reminders' ?></button>
        </div>
      </form>
    </section>

    <section class="card">
      <div class="card-head">
        <div>
          <h2>Scheduled meetings</h2>
          <p class="sub">Smart slots: twice daily from 2 days before, then 1 hour and 10 minutes before.</p>
        </div>
        <span class="stat-pill"><?= count($meetings) ?> meeting<?= count($meetings) === 1 ? '' : 's' ?></span>
      </div>

      <?php if ($meetings === []): ?>
        <div class="empty">No meetings yet. Create the first one on the left.</div>
      <?php endif; ?>

      <?php foreach ($meetings as $meeting): ?>
        <?php
          $isActive = (int) ($meeting['active'] ?? 0) === 1;
          $nextSlot = meeting_attend_next_slot($meeting);
          $sentSlots = meeting_attend_slots_sent_map($meeting);
          $sentCount = count($sentSlots);
        ?>
        <article class="meeting">
          <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
            <div>
              <h3><?= meeting_attend_h((string) $meeting['title']) ?></h3>
              <div class="meta"><?= meeting_attend_h(meeting_attend_format_kigali((string) $meeting['meeting_at'])) ?></div>
              <div class="meta"><a href="<?= meeting_attend_h((string) $meeting['join_url']) ?>" target="_blank" rel="noopener">Open join link</a></div>
            </div>
            <span class="badge <?= $isActive ? 'on' : 'off' ?>"><?= $isActive ? 'Reminding' : 'Paused' ?></span>
          </div>
          <div class="chips">
            <span class="chip"><?= (int) ($meeting['attendee_count'] ?? 0) ?> attendee(s)</span>
            <span class="chip"><?= (int) $sentCount ?> slot(s) sent</span>
            <?php if ($nextSlot): ?>
              <span class="chip">Next: <?= meeting_attend_h((string) $nextSlot['label']) ?> · <?= meeting_attend_h($nextSlot['at']->format('D M j, g:i A')) ?></span>
            <?php else: ?>
              <span class="chip">All smart slots done</span>
            <?php endif; ?>
            <?php if (!empty($meeting['last_reminder_at'])): ?>
              <span class="chip">Last UTC <?= meeting_attend_h((string) $meeting['last_reminder_at']) ?></span>
            <?php endif; ?>
          </div>
          <div class="actions" style="justify-content:flex-start;margin-top:12px">
            <a class="btn btn-ghost" href="?edit=<?= (int) $meeting['id'] ?>">Edit</a>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="remind_now">
              <input type="hidden" name="id" value="<?= (int) $meeting['id'] ?>">
              <button class="ghost action" type="submit">Remind now</button>
            </form>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int) $meeting['id'] ?>">
              <input type="hidden" name="active" value="<?= $isActive ? '0' : '1' ?>">
              <button class="ghost action" type="submit"><?= $isActive ? 'Pause' : 'Resume' ?></button>
            </form>
            <form method="post" onsubmit="return confirm('Delete this meeting and stop reminders?');">
              <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $meeting['id'] ?>">
              <button class="danger action" type="submit">Delete</button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  </div>
</div>
<script>
(() => {
  const searchInput = document.getElementById('staffSearch');
  const items = Array.from(document.querySelectorAll('.staff-item'));
  const empty = document.getElementById('staffEmpty');
  const filterMeta = document.getElementById('staffFilterMeta');
  const selectedMeta = document.getElementById('staffSelectedMeta');
  const selectedPill = document.getElementById('selectedCountPill');
  const selectedBar = document.getElementById('selectedBar');
  const total = items.length;

  function normalize(value) {
    return String(value || '').toLowerCase().trim();
  }

  function selectedItems() {
    return items.filter((item) => item.querySelector('input')?.checked);
  }

  function syncSelectedUi() {
    const selected = selectedItems();
    const count = selected.length;
    selectedMeta.textContent = count + ' selected';
    selectedPill.textContent = count + ' selected';
    selectedBar.innerHTML = '';
    if (count === 0) {
      selectedBar.classList.remove('show');
      return;
    }
    selectedBar.classList.add('show');
    selected.slice(0, 12).forEach((item) => {
      const chip = document.createElement('span');
      chip.className = 'selected-chip';
      const name = item.dataset.name || 'Staff';
      chip.innerHTML = '<span></span><button type="button" aria-label="Remove">×</button>';
      chip.querySelector('span').textContent = name;
      chip.querySelector('button').addEventListener('click', () => {
        const box = item.querySelector('input');
        if (box) box.checked = false;
        item.classList.remove('is-checked');
        syncSelectedUi();
      });
      selectedBar.appendChild(chip);
    });
    if (count > 12) {
      const more = document.createElement('span');
      more.className = 'selected-chip';
      more.textContent = '+' + (count - 12) + ' more';
      selectedBar.appendChild(more);
    }
  }

  function applyFilter() {
    const q = normalize(searchInput.value);
    let visible = 0;
    items.forEach((item) => {
      const hay = item.dataset.search || '';
      const match = q === '' || hay.includes(q);
      item.classList.toggle('is-hidden', !match);
      if (match) visible += 1;
    });
    empty.classList.toggle('show', visible === 0 && total > 0);
    filterMeta.textContent = 'Showing ' + visible + ' of ' + total + ' staff';
  }

  items.forEach((item) => {
    const box = item.querySelector('input');
    if (!box) return;
    box.addEventListener('change', () => {
      item.classList.toggle('is-checked', box.checked);
      syncSelectedUi();
    });
  });

  searchInput.addEventListener('input', applyFilter);

  document.getElementById('selectVisibleBtn').addEventListener('click', () => {
    items.forEach((item) => {
      if (item.classList.contains('is-hidden')) return;
      const box = item.querySelector('input');
      if (!box) return;
      box.checked = true;
      item.classList.add('is-checked');
    });
    syncSelectedUi();
  });

  document.getElementById('clearVisibleBtn').addEventListener('click', () => {
    items.forEach((item) => {
      if (item.classList.contains('is-hidden')) return;
      const box = item.querySelector('input');
      if (!box) return;
      box.checked = false;
      item.classList.remove('is-checked');
    });
    syncSelectedUi();
  });

  document.getElementById('clearAllBtn').addEventListener('click', () => {
    items.forEach((item) => {
      const box = item.querySelector('input');
      if (!box) return;
      box.checked = false;
      item.classList.remove('is-checked');
    });
    syncSelectedUi();
  });

  applyFilter();
  syncSelectedUi();

  setInterval(() => {
    fetch('cron_meeting_attend_reminders.php?ping=1', { credentials: 'same-origin' }).catch(() => {});
  }, 60000);
})();
</script>
</body>
</html>
