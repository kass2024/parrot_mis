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

// Opportunistic due-reminder pass whenever staff open this page.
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
$formEvery = (string) ($editing['remind_every_minutes'] ?? ($_POST['remind_every_minutes'] ?? '120'));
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Meeting Attend Management</title>
<style>
@import url("https://fonts.googleapis.com/css2?family=Manrope:wght@500;600;700;800&display=swap");
:root {
  --ink:#0f1c2e; --muted:#475569; --line:#d7e3db; --green:<?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?>;
  --soft:#eef6f1; --danger:#b91c1c;
}
* { box-sizing:border-box; }
body {
  margin:0; color:var(--ink); font-family:Manrope,"Segoe UI",system-ui,sans-serif;
  background:radial-gradient(1000px 420px at 0% -10%, rgba(21,128,61,.10), transparent 55%), #f3f6f4;
}
.wrap { max-width:1180px; margin:0 auto; padding:22px 18px 48px; }
.hero { display:flex; justify-content:space-between; gap:16px; align-items:flex-end; margin-bottom:16px; padding-bottom:12px; border-bottom:1px solid var(--line); }
.hero h1 { margin:0; font-size:28px; letter-spacing:-.04em; }
.hero p { margin:6px 0 0; color:var(--muted); font-weight:650; font-size:14px; }
.grid { display:grid; grid-template-columns:minmax(0,1.05fr) minmax(0,.95fr); gap:16px; align-items:start; }
.card { background:#fff; border:1px solid var(--line); border-radius:16px; padding:18px; box-shadow:0 8px 24px rgba(15,28,46,.04); }
.card h2 { margin:0 0 4px; font-size:18px; }
.sub { margin:0 0 14px; color:var(--muted); font-size:13px; font-weight:650; }
label { display:block; font-size:12px; font-weight:800; letter-spacing:.03em; text-transform:uppercase; color:var(--muted); margin:0 0 6px; }
input, select, textarea {
  width:100%; border:1px solid var(--line); border-radius:12px; padding:11px 12px;
  font:650 14px Manrope,sans-serif; color:var(--ink); background:#fff;
}
textarea { min-height:84px; resize:vertical; }
.field { margin-bottom:12px; }
.row2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.staff-box {
  max-height:280px; overflow:auto; border:1px solid var(--line); border-radius:12px; padding:8px;
  background:#fafdfb;
}
.staff-item {
  display:flex; gap:10px; align-items:flex-start; padding:8px; border-radius:10px;
}
.staff-item:hover { background:#f0fdf4; }
.staff-item strong { display:block; font-size:14px; }
.staff-item span { display:block; color:var(--muted); font-size:12px; font-weight:650; }
.actions { display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; margin-top:14px; }
.btn, button {
  border:0; border-radius:10px; padding:10px 14px; font:800 13px Manrope,sans-serif;
  cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:6px;
}
.btn-primary, button.primary { background:var(--green); color:#fff; }
.btn-ghost, button.ghost { background:#fff; color:var(--ink); border:1px solid var(--line); }
.btn-danger, button.danger { background:var(--danger); color:#fff; }
.meeting {
  border:1px solid var(--line); border-radius:14px; padding:14px; margin-top:10px;
  background:linear-gradient(180deg,#fcfefd,#fff);
}
.meeting h3 { margin:0 0 4px; font-size:16px; }
.meta { color:var(--muted); font-size:13px; font-weight:650; }
.chips { display:flex; flex-wrap:wrap; gap:6px; margin-top:8px; }
.chip { background:var(--soft); border:1px solid #bbf7d0; color:#166534; border-radius:999px; padding:4px 9px; font-size:12px; font-weight:800; }
.badge { display:inline-flex; padding:3px 8px; border-radius:999px; font-size:11px; font-weight:800; }
.badge.on { background:#dcfce7; color:#166534; }
.badge.off { background:#fee2e2; color:#991b1b; }
.err { background:#fef2f2; color:#991b1b; border:1px solid #fecaca; border-radius:12px; padding:10px 12px; font-weight:750; margin-bottom:12px; }
.ok { background:#ecfdf3; color:#166534; border:1px solid #bbf7d0; border-radius:12px; padding:10px 12px; font-weight:750; margin-bottom:12px; }
.empty { text-align:center; color:var(--muted); font-weight:700; padding:18px; border:1px dashed var(--line); border-radius:12px; }
@media (max-width:960px){ .grid,.row2 { grid-template-columns:1fr; } .hero{flex-direction:column;align-items:flex-start;} }
</style>
</head>
<body>
<div class="wrap">
  <div class="hero">
    <div>
      <h1>Meeting Attend Management</h1>
      <p>Schedule staff meetings in Kigali time, pick attendees, and keep reminding by email + WhatsApp.</p>
    </div>
    <a class="btn btn-ghost" href="francophonie-meeting-invitation.php">Open Meeting Invitation</a>
  </div>

  <?php if ($error !== ''): ?><p class="err"><?= meeting_attend_h($error) ?></p><?php endif; ?>
  <?php if ($notice !== ''): ?><p class="ok"><?= meeting_attend_h($notice) ?></p><?php endif; ?>

  <div class="grid">
    <section class="card">
      <h2><?= $editing ? 'Edit meeting' : 'Create meeting' ?></h2>
      <p class="sub">Times are stored and shown in Africa/Kigali. Reminders continue until 30 minutes after start.</p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <div class="field">
          <label>Meeting name</label>
          <input name="title" required maxlength="220" value="<?= meeting_attend_h($formTitle) ?>" placeholder="e.g. Weekly admissions standup">
        </div>
        <div class="row2">
          <div class="field">
            <label>Meeting time (Kigali)</label>
            <input type="datetime-local" name="meeting_at" required value="<?= meeting_attend_h($formWhen) ?>">
          </div>
          <div class="field">
            <label>Remind every (minutes)</label>
            <input type="number" name="remind_every_minutes" min="15" max="1440" step="15" value="<?= meeting_attend_h($formEvery) ?>">
          </div>
        </div>
        <div class="field">
          <label>Joining link</label>
          <input name="join_url" type="url" required value="<?= meeting_attend_h($formJoin) ?>" placeholder="https://…">
        </div>
        <div class="field">
          <label>Notes (optional)</label>
          <textarea name="notes" placeholder="Agenda or dial-in details"><?= meeting_attend_h($formNotes) ?></textarea>
        </div>
        <div class="field">
          <label>Who should attend (from Staff Management)</label>
          <div class="staff-box">
            <?php if ($staff === []): ?>
              <p class="empty">No staff accounts found.</p>
            <?php endif; ?>
            <?php foreach ($staff as $person): ?>
              <label class="staff-item">
                <input type="checkbox" name="attendees[]" value="<?= (int) $person['id'] ?>" <?= isset($selectedAttendees[(int) $person['id']]) ? 'checked' : '' ?>>
                <span>
                  <strong><?= meeting_attend_h((string) $person['name']) ?></strong>
                  <span><?= meeting_attend_h((string) $person['email'] ?: 'No email') ?> · <?= meeting_attend_h((string) $person['phone'] ?: 'No phone') ?></span>
                </span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="actions">
          <?php if ($editing): ?>
            <a class="btn btn-ghost" href="meeting-attend-management.php">Cancel edit</a>
          <?php endif; ?>
          <button class="primary" type="submit"><?= $editing ? 'Save changes & remind' : 'Save & start reminders' ?></button>
        </div>
      </form>
    </section>

    <section class="card">
      <h2>Scheduled meetings</h2>
      <p class="sub">Active meetings keep nudging attendees by email and WhatsApp on the interval you set.</p>
      <?php if ($meetings === []): ?>
        <div class="empty">No meetings yet. Create the first one on the left.</div>
      <?php endif; ?>
      <?php foreach ($meetings as $meeting): ?>
        <?php $isActive = (int) ($meeting['active'] ?? 0) === 1; ?>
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
            <span class="chip">Every <?= (int) ($meeting['remind_every_minutes'] ?? 120) ?> min</span>
            <?php if (!empty($meeting['last_reminder_at'])): ?>
              <span class="chip">Last reminder UTC <?= meeting_attend_h((string) $meeting['last_reminder_at']) ?></span>
            <?php endif; ?>
          </div>
          <div class="actions" style="justify-content:flex-start;margin-top:10px">
            <a class="btn btn-ghost" href="?edit=<?= (int) $meeting['id'] ?>">Edit</a>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="remind_now">
              <input type="hidden" name="id" value="<?= (int) $meeting['id'] ?>">
              <button class="ghost" type="submit">Remind now</button>
            </form>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int) $meeting['id'] ?>">
              <input type="hidden" name="active" value="<?= $isActive ? '0' : '1' ?>">
              <button class="ghost" type="submit"><?= $isActive ? 'Pause' : 'Resume' ?></button>
            </form>
            <form method="post" onsubmit="return confirm('Delete this meeting and stop reminders?');">
              <input type="hidden" name="csrf_token" value="<?= meeting_attend_h((string) $_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $meeting['id'] ?>">
              <button class="danger" type="submit">Delete</button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  </div>
</div>
<script>
// Keep reminders moving while this page stays open.
setInterval(() => {
  fetch('cron_meeting_attend_reminders.php?ping=1', { credentials: 'same-origin' }).catch(() => {});
}, 60000);
</script>
</body>
</html>
