<?php
declare(strict_types=1);

$isStaffAdd = (string) ($_GET['staff'] ?? $_POST['staff_add'] ?? '') === '1';

if (session_status() === PHP_SESSION_NONE) {
    if ($isStaffAdd) {
        session_start();
    } else {
        session_name('CANADA_SHORT_COURSES_FORM');
        session_start();
    }
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/canada_short_courses_schema.php';
if ($isStaffAdd) {
    require_once __DIR__ . '/helpers/role.php';
}
csc_ensure_schema($conn);

if ($isStaffAdd) {
    $adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
    if ($adminId <= 0) {
        header('Location: admin-login.php');
        exit;
    }
}

$error = '';
$doneRef = '';
$doneUser = '';
$accessBlocked = false;
$accessMessage = '';
$inviteToken = '';
$trades = csc_trade_categories();
$months = csc_intake_months();

if ($isStaffAdd) {
    $userId = 'csc_staff_' . bin2hex(random_bytes(6)) . '_' . time();
} else {
    $inviteToken = csc_normalize_invite_token((string) ($_GET['t'] ?? $_POST['invite_token'] ?? $_SESSION['csc_invite_token'] ?? ''));
    if ($inviteToken === '') {
        $accessBlocked = true;
        $accessMessage = 'This Short Courses form is private. Ask Parrot for your personal one-time application link.';
        $userId = '';
    } else {
        $invite = csc_find_invite_token($conn, $inviteToken);
        if ($invite === null) {
            $accessBlocked = true;
            $accessMessage = 'This application link is invalid. Request a new private link from Parrot.';
            $userId = '';
        } elseif (!empty($invite['revoked_at'])) {
            $accessBlocked = true;
            $accessMessage = 'This application link was revoked. Request a new private link from Parrot.';
            $userId = '';
        } elseif (!empty($invite['used_at'])) {
            $doneRef = (string) ($invite['application_reference'] ?? '');
            $doneUser = 'invite_' . substr($inviteToken, 0, 12);
            if ($doneRef === '' && !empty($invite['application_id'])) {
                $lookupId = (int) $invite['application_id'];
                $st = $conn->prepare('SELECT reference_id, user_id FROM canada_short_courses_applications WHERE id = ? LIMIT 1');
                if ($st) {
                    $st->bind_param('i', $lookupId);
                    $st->execute();
                    $existing = $st->get_result()->fetch_assoc();
                    $st->close();
                    if ($existing) {
                        $doneRef = (string) $existing['reference_id'];
                        $doneUser = (string) $existing['user_id'];
                    }
                }
            }
            if ($doneRef === '') {
                $accessBlocked = true;
                $accessMessage = 'This one-time application link has already been used and cannot be shared with another student.';
            }
            $userId = $doneUser;
        } else {
            $_SESSION['csc_invite_token'] = $inviteToken;
            csc_mark_invite_opened($conn, $inviteToken);
            $sessionKey = 'csc_uid_' . $inviteToken;
            if (empty($_SESSION[$sessionKey]) || !preg_match('/^csc_[a-zA-Z0-9_]+$/', (string) $_SESSION[$sessionKey])) {
                $_SESSION[$sessionKey] = 'csc_' . bin2hex(random_bytes(6)) . '_' . time();
            }
            $userId = (string) $_SESSION[$sessionKey];
            $st = $conn->prepare('SELECT reference_id FROM canada_short_courses_applications WHERE user_id = ? OR invite_token = ? LIMIT 1');
            if ($st) {
                $st->bind_param('ss', $userId, $inviteToken);
                $st->execute();
                $existing = $st->get_result()->fetch_assoc();
                $st->close();
                if ($existing) {
                    $doneRef = (string) $existing['reference_id'];
                    $doneUser = $userId;
                }
            }
        }
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $doneRef === '' && !$accessBlocked) {
    try {
        if (!$isStaffAdd) {
            $inviteToken = csc_normalize_invite_token((string) ($_POST['invite_token'] ?? $_SESSION['csc_invite_token'] ?? ''));
            $invite = csc_find_invite_token($conn, $inviteToken);
            if (!csc_invite_is_usable($invite)) {
                throw new RuntimeException('This one-time application link is no longer valid. Request a new private link.');
            }
        } else {
            $inviteToken = '';
        }

        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $dob = trim((string) ($_POST['date_of_birth'] ?? ''));
        $nationality = trim((string) ($_POST['nationality'] ?? ''));
        $passportNumber = trim((string) ($_POST['passport_number'] ?? ''));
        $residence = trim((string) ($_POST['country_of_residence'] ?? ''));
        $emailRaw = filter_var(trim((string) ($_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $trade = trim((string) ($_POST['trade_category'] ?? ''));
        $preferred = trim((string) ($_POST['preferred_course'] ?? ''));
        $alternative = trim((string) ($_POST['alternative_course'] ?? ''));
        $intakeMonth = (int) ($_POST['intake_month'] ?? 0);
        $intakeYear = (int) ($_POST['intake_year'] ?? 0);
        $duration = trim((string) ($_POST['preferred_duration'] ?? ''));
        $education = trim((string) ($_POST['highest_education'] ?? ''));
        $school = trim((string) ($_POST['school_institution'] ?? ''));
        $yearCompleted = trim((string) ($_POST['year_completed'] ?? ''));
        $hasCert = isset($_POST['has_secondary_certificate']) ? 1 : 0;
        $work = trim((string) ($_POST['work_experience'] ?? ''));
        $englishConv = isset($_POST['english_conversational']) ? 1 : 0;
        $englishAssess = isset($_POST['english_assessment']) ? 1 : 0;
        $accommodation = trim((string) ($_POST['accommodation'] ?? ''));
        $statement = trim((string) ($_POST['personal_statement'] ?? ''));

        if ($fullName === '' || mb_strlen($fullName) > 200) {
            throw new RuntimeException('Enter the full name as in the passport.');
        }
        if ($emailRaw === false) {
            throw new RuntimeException('Enter a valid email address.');
        }
        $email = (string) $emailRaw;
        if ($phone === '') {
            throw new RuntimeException('Enter a phone / WhatsApp number.');
        }
        if (!isset($trades[$trade])) {
            throw new RuntimeException('Select one preferred trade category.');
        }
        if ($preferred === '') {
            throw new RuntimeException('Enter the preferred specific course.');
        }
        if ($intakeMonth < 1 || $intakeMonth > 12 || $intakeYear < 2024 || $intakeYear > 2100) {
            throw new RuntimeException('Select a valid intake month and year.');
        }
        if (!in_array($accommodation, ['requested', 'own'], true)) {
            throw new RuntimeException('Select an accommodation option.');
        }
        if ($dob !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
            throw new RuntimeException('Use a valid date of birth.');
        }
        if (!isset($_POST['declaration_agreed'])) {
            throw new RuntimeException('Please confirm the applicant declaration before submitting.');
        }
        $dobSql = $dob !== '' ? $dob : null;

        $passport = csc_resolve_document($_FILES['passport_file'] ?? [], (string) ($_POST['passport_saved'] ?? ''), 'passport');
        $cv = csc_resolve_document($_FILES['cv_file'] ?? [], (string) ($_POST['cv_saved'] ?? ''), 'cv');
        $academic = csc_resolve_document($_FILES['academic_file'] ?? [], (string) ($_POST['academic_saved'] ?? ''), 'academic');

        $reference = csc_next_reference($conn);
        $source = $isStaffAdd ? 'staff' : 'invite';
        $stmt = $conn->prepare(
            'INSERT INTO canada_short_courses_applications
             (user_id, reference_id, full_name, date_of_birth, nationality, passport_number, country_of_residence,
              email, phone, trade_category, preferred_course, alternative_course, intake_month, intake_year,
              preferred_duration, highest_education, school_institution, year_completed, has_secondary_certificate,
              work_experience, english_conversational, english_assessment, accommodation, personal_statement,
              passport_file, cv_file, academic_file, source, invite_token)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        if (!$stmt) {
            throw new RuntimeException('Could not save the application.');
        }
        $stmt->bind_param(
            'ssssssssssssiissssisiisssssss',
            $userId,
            $reference,
            $fullName,
            $dobSql,
            $nationality,
            $passportNumber,
            $residence,
            $email,
            $phone,
            $trade,
            $preferred,
            $alternative,
            $intakeMonth,
            $intakeYear,
            $duration,
            $education,
            $school,
            $yearCompleted,
            $hasCert,
            $work,
            $englishConv,
            $englishAssess,
            $accommodation,
            $statement,
            $passport,
            $cv,
            $academic,
            $source,
            $inviteToken
        );
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not save the application. Please try again.');
        }
        $applicationId = (int) $stmt->insert_id;
        $stmt->close();

        if (!$isStaffAdd) {
            if (!csc_mark_invite_used($conn, $inviteToken, $applicationId, $reference)) {
                $del = $conn->prepare('DELETE FROM canada_short_courses_applications WHERE id = ? LIMIT 1');
                if ($del) {
                    $del->bind_param('i', $applicationId);
                    $del->execute();
                    $del->close();
                }
                throw new RuntimeException('This one-time application link was just used. Contact Parrot if you need help.');
            }
            unset($_SESSION['csc_invite_token'], $_SESSION['csc_uid_' . $inviteToken]);
            csc_session_uploads_clear($inviteToken);
        } else {
            $adminIdClear = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
            csc_session_uploads_clear('staff_' . $adminIdClear);
        }

        $doneRef = $reference;
        $doneUser = $userId;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$uploadBagKey = $isStaffAdd
    ? ('staff_' . (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0))
    : $inviteToken;
$savedUploads = (!$accessBlocked && $doneRef === '') ? csc_session_uploads_bag($uploadBagKey) : [];
$savedPassport = is_array($savedUploads['passport'] ?? null) ? $savedUploads['passport'] : ['path' => '', 'name' => ''];
$savedCv = is_array($savedUploads['cv'] ?? null) ? $savedUploads['cv'] : ['path' => '', 'name' => ''];
$savedAcademic = is_array($savedUploads['academic'] ?? null) ? $savedUploads['academic'] : ['path' => '', 'name' => ''];
if ($savedPassport['path'] === '' && isset($_POST['passport_saved'])) {
    $savedPassport = ['path' => (string) $_POST['passport_saved'], 'name' => (string) ($_POST['passport_saved_name'] ?? 'Passport')];
}
if ($savedCv['path'] === '' && isset($_POST['cv_saved'])) {
    $savedCv = ['path' => (string) $_POST['cv_saved'], 'name' => (string) ($_POST['cv_saved_name'] ?? 'CV')];
}
if ($savedAcademic['path'] === '' && isset($_POST['academic_saved'])) {
    $savedAcademic = ['path' => (string) $_POST['academic_saved'], 'name' => (string) ($_POST['academic_saved_name'] ?? 'Academic')];
}

$p = static function (string $key, string $default = '') : string {
    return trim((string) ($_POST[$key] ?? $default));
};
$checkedPost = static function (string $key) : bool {
    return isset($_POST[$key]);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Canada Short Courses — Career Technical Centre | Parrot Canada</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
@import url("https://fonts.googleapis.com/css2?family=Manrope:wght@500;600;700;800&display=swap");
:root {
  --green:#1b4332; --mid:#2d6a4f; --leaf:#40916c; --ink:#122018; --muted:#5c6b63;
  --line:#d5e0d9; --bg:#eef3f0; --red:#b42318; --soft:#e8f3ec; --card:#fff;
}
* { box-sizing:border-box; }
body {
  margin:0; font-family:Manrope,"Segoe UI",system-ui,sans-serif; color:var(--ink);
  background:
    radial-gradient(1200px 500px at 10% -10%, rgba(64,145,108,.18), transparent 55%),
    radial-gradient(900px 420px at 100% 0%, rgba(27,67,50,.14), transparent 50%),
    linear-gradient(180deg, #f7faf8 0%, var(--bg) 40%, #e7eee9 100%);
  min-height:100vh;
}
.wrap { width:min(980px,100%); margin:0 auto; padding:clamp(.75rem,2.5vw,1.35rem) clamp(.75rem,3vw,1.2rem) 3rem; }
.letterhead, .letter-footer {
  display:block; width:100%; height:auto; margin:0 0 14px; border-radius:14px;
  box-shadow:0 14px 34px rgba(18,32,24,.1);
}
.letter-footer { margin:18px 0 0; }
.hero {
  position:relative; overflow:hidden; color:#fff; border-radius:22px;
  padding:clamp(1.15rem,3.5vw,1.7rem); margin-bottom:.95rem;
  background:linear-gradient(135deg,#0f2b21 0%, #1b4332 42%, #2d6a4f 78%, #40916c 100%);
  box-shadow:0 18px 40px rgba(15,43,33,.22);
}
.hero::after {
  content:""; position:absolute; inset:auto -20% -55% auto; width:280px; height:280px; border-radius:50%;
  background:rgba-gradient(circle, rgba(255,255,255,.16), transparent 68%); pointer-events:none;
}
.kicker {
  display:inline-flex; align-items:center; gap:.4rem; background:rgba(255,255,255,.14);
  border:1px solid rgba(255,255,255,.18); border-radius:999px; padding:.34rem .78rem;
  font-size:.72rem; font-weight:800; letter-spacing:.07em; text-transform:uppercase;
}
.hero h1 { margin:.65rem 0 0; font-size:clamp(1.35rem,4.2vw,2rem); letter-spacing:-.03em; line-height:1.15; max-width:18ch; }
.hero p { margin:.6rem 0 0; color:rgba(255,255,255,.92); line-height:1.55; max-width:62ch; font-weight:600; font-size:clamp(.9rem,2.8vw,.98rem); }
.live-pill {
  display:inline-flex; align-items:center; gap:.4rem; margin-top:.85rem; background:rgba(255,255,255,.12);
  border-radius:999px; padding:.35rem .75rem; font-size:.78rem; font-weight:700;
}
.live-pill i { color:#95d5b2; }
.section {
  background:var(--card); border:1px solid rgba(27,67,50,.08); border-radius:18px;
  padding:clamp(1rem,3vw,1.35rem); margin-bottom:.9rem;
  box-shadow:0 10px 28px rgba(18,32,24,.05);
  animation:rise .45s ease both;
}
.section:nth-of-type(2){animation-delay:.04s} .section:nth-of-type(3){animation-delay:.08s}
.section:nth-of-type(4){animation-delay:.12s} .section:nth-of-type(5){animation-delay:.16s}
@keyframes rise { from { opacity:0; transform:translateY(10px);} to { opacity:1; transform:none;} }
.section-head { display:flex; align-items:flex-start; gap:.75rem; margin-bottom:.85rem; }
.step {
  flex:0 0 auto; width:34px; height:34px; border-radius:11px; display:grid; place-items:center;
  background:linear-gradient(145deg,var(--green),var(--mid)); color:#fff; font:800 .85rem Manrope,sans-serif;
  box-shadow:0 8px 16px rgba(27,67,50,.2);
}
.section-head h2 { margin:0; font-size:clamp(1rem,3.4vw,1.12rem); color:var(--green); letter-spacing:-.02em; }
.section-head p { margin:.25rem 0 0; color:var(--muted); font-size:.88rem; font-weight:650; line-height:1.4; }
.grid { display:grid; gap:.85rem 1rem; }
@media (min-width:720px){ .grid.two{grid-template-columns:1fr 1fr;} }
label.field { display:block; margin:0 0 .35rem; font-size:.76rem; font-weight:800; color:#1c2b23; letter-spacing:.04em; text-transform:uppercase; }
label.field.req::after { content:" *"; color:var(--red); }
input, select, textarea {
  width:100%; border:1.5px solid var(--line); border-radius:12px; padding:12px 13px;
  font:650 15px Manrope,sans-serif; color:var(--ink); background:#fbfcfb; min-height:48px;
  transition:border-color .15s ease, box-shadow .15s ease, background .15s ease;
}
textarea { min-height:110px; resize:vertical; }
input:focus, select:focus, textarea:focus {
  outline:none; border-color:var(--mid); background:#fff;
  box-shadow:0 0 0 4px rgba(45,106,79,.14);
}
.choice-grid { display:grid; gap:.55rem; }
@media (min-width:760px){ .choice-grid{grid-template-columns:1fr 1fr;} }
.choice {
  display:flex; gap:.7rem; align-items:flex-start; border:1.5px solid var(--line); border-radius:14px;
  padding:.85rem .9rem; background:#fff; cursor:pointer; transition:border-color .15s, background .15s, transform .15s;
}
.choice:hover { border-color:#b7c7bd; transform:translateY(-1px); }
.choice:has(input:checked) {
  border-color:var(--green); background:linear-gradient(180deg,#f4fbf7,#eaf6ef);
  box-shadow:0 0 0 3px rgba(27,67,50,.08);
}
.choice input { width:18px; height:18px; margin-top:2px; accent-color:var(--green); flex:0 0 auto; min-height:0; }
.choice span { font-weight:700; color:#24362c; line-height:1.35; font-size:.92rem; }
.months { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.5rem; }
@media (min-width:720px){ .months{grid-template-columns:repeat(4,minmax(0,1fr));} }
@media (min-width:960px){ .months{grid-template-columns:repeat(6,minmax(0,1fr));} }
.month {
  border:1.5px solid var(--line); border-radius:12px; padding:.7rem .35rem; text-align:center;
  font:800 .78rem Manrope,sans-serif; cursor:pointer; background:#fff; transition:.15s ease;
}
.month:hover { border-color:#b7c7bd; }
.month:has(input:checked) {
  border-color:var(--green); background:linear-gradient(180deg,#f4fbf7,#e7f4ec); color:var(--green);
  box-shadow:0 6px 14px rgba(27,67,50,.1);
}
.month input { display:none; }
.checks { display:grid; gap:.5rem; }
.check {
  display:flex; gap:.65rem; align-items:flex-start; font-weight:650; color:#24362c;
  background:#f8fbf9; border:1px solid var(--line); border-radius:12px; padding:.75rem .85rem;
}
.check input { margin-top:3px; accent-color:var(--green); width:18px; height:18px; min-height:0; }
.docs { display:grid; gap:.8rem; }
@media (min-width:800px){ .docs{grid-template-columns:1fr 1fr 1fr;} }
.doc {
  border:1.5px solid var(--line); border-radius:16px; padding:1rem .95rem 1.05rem; background:
    linear-gradient(180deg,#ffffff,#f7faf8); min-height:180px; display:flex; flex-direction:column;
}
.doc-ico {
  width:40px; height:40px; border-radius:12px; display:grid; place-items:center; margin-bottom:.65rem;
  background:rgba(27,67,50,.08); color:var(--green); font-size:1rem;
}
.doc strong { display:block; color:var(--green); font-size:.95rem; }
.doc .hint { margin:.35rem 0 .85rem; color:var(--muted); font-size:.8rem; font-weight:650; line-height:1.4; flex:1; }
.zone {
  border:2px dashed #b9cbbf; border-radius:12px; padding:.9rem .7rem; text-align:center; cursor:pointer;
  background:#fbfcfb; transition:border-color .15s, background .15s, transform .15s; min-height:88px;
  display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.25rem;
}
.zone:hover, .zone.dragover { border-color:var(--mid); background:#eef7f2; transform:translateY(-1px); }
.zone.is-saved { border-style:solid; border-color:var(--leaf); background:#eef8f2; }
.zone .zt { font-weight:800; color:var(--green); font-size:.84rem; }
.zone .zs { font-size:.74rem; color:var(--muted); font-weight:650; }
.zone input { display:none; }
.progress {
  display:none; width:100%; height:7px; border-radius:999px; background:#dfe8e2; overflow:hidden; margin-top:.55rem;
}
.progress > span { display:block; height:100%; width:0; background:linear-gradient(90deg,var(--mid),var(--leaf)); transition:width .15s linear; }
.chip {
  display:none; margin-top:.55rem; align-items:center; justify-content:space-between; gap:.5rem;
  background:#f1f8f4; border:1px solid #c7e4d3; border-radius:10px; padding:.55rem .65rem; font-size:.8rem; font-weight:700;
}
.chip.show { display:flex; }
.chip span { min-width:0; overflow-wrap:anywhere; color:var(--green); }
.chip button {
  border:0; background:#fff; color:#991b1b; border:1px solid #fecaca; border-radius:8px;
  padding:.3rem .55rem; font:750 .72rem Manrope,sans-serif; cursor:pointer; white-space:nowrap;
}
.decl {
  background:linear-gradient(180deg,#f3faf6,#e8f3ec); border:1px solid #c8e6d3; border-radius:14px;
  padding:1rem 1.05rem; color:#24362c; font-weight:650; line-height:1.55;
}
.decl-check {
  display:flex; gap:.7rem; align-items:flex-start; margin-top:.85rem;
  background:#fff; border:1.5px solid var(--line); border-radius:14px; padding:.9rem .95rem;
  cursor:pointer; transition:border-color .15s, background .15s, box-shadow .15s;
}
.decl-check:hover { border-color:#b7c7bd; }
.decl-check:has(input:checked) {
  border-color:var(--green); background:linear-gradient(180deg,#f4fbf7,#eaf6ef);
  box-shadow:0 0 0 3px rgba(27,67,50,.08);
}
.decl-check input { width:18px; height:18px; margin-top:2px; accent-color:var(--green); flex:0 0 auto; min-height:0; }
.decl-check span { font-weight:750; color:#1c2b23; line-height:1.4; font-size:.92rem; }
.decl-check.is-error { border-color:#b91c1c; box-shadow:0 0 0 3px rgba(185,28,28,.1); }
.submit-wrap { margin-top:.35rem; }
button[type=submit] {
  width:100%; background:linear-gradient(135deg,#143326,#1b4332 45%,#2d6a4f); color:#fff; border:0;
  border-radius:14px; min-height:54px; font:800 1rem Manrope,sans-serif; cursor:pointer;
  box-shadow:0 14px 28px rgba(20,51,38,.22); transition:transform .15s ease, filter .15s ease;
}
button[type=submit]:hover { filter:brightness(1.05); transform:translateY(-1px); }
button[type=submit]:disabled { opacity:.7; cursor:wait; transform:none; }
.err {
  background:#fef2f2; border:1px solid #fecaca; color:#991b1b; border-radius:14px;
  padding:.95rem 1rem; margin-bottom:.9rem; font-weight:750;
}
.ok-card {
  background:#fff; border:1px solid #d7e8dd; border-radius:18px; padding:clamp(1.2rem,4vw,1.8rem);
  text-align:center; box-shadow:0 12px 30px rgba(18,32,24,.06);
}
.ok-card h2 { margin:0 0 .4rem; color:var(--green); }
.ref {
  font-family:ui-monospace,Consolas,monospace; background:#f1f6f3; padding:.85rem 1rem; border-radius:10px;
  display:inline-block; margin:.65rem 0; font-weight:800; word-break:break-word;
}
.save-toast {
  position:fixed; right:14px; bottom:14px; z-index:40; background:#123528; color:#fff;
  border-radius:999px; padding:.65rem 1rem; font:750 .84rem Manrope,sans-serif;
  box-shadow:0 12px 28px rgba(18,32,24,.28); opacity:0; transform:translateY(10px);
  pointer-events:none; transition:opacity .2s ease, transform .2s ease;
}
.save-toast.show { opacity:1; transform:none; }
.save-toast.err { background:#991b1b; }
@media (max-width:560px) {
  .section-head { gap:.6rem; }
  .step { width:30px; height:30px; border-radius:9px; font-size:.78rem; }
  .choice { padding:.75rem .8rem; }
}
</style>
</head>
<body>
<div class="wrap">
  <img class="letterhead" src="assets/qatar-contract/letterhead.png" alt="Parrot Canada Visa Consultant Company">

  <div class="hero">
    <span class="kicker"><i class="fa-solid fa-graduation-cap"></i> Canada · Career Technical Centre</span>
    <h1>Short Courses Admission Form</h1>
    <p>Private one-time link · Monthly intakes · Passport, CV and academic documents upload instantly as you choose them.</p>
    <div class="live-pill"><i class="fa-solid fa-cloud-arrow-up"></i> Live document save enabled</div>
  </div>

  <?php if ($accessBlocked): ?>
    <div class="ok-card">
      <h2>Private one-time link required</h2>
      <p><?= csc_h($accessMessage) ?></p>
      <p style="color:var(--muted);font-weight:650;margin-top:.8rem">Each student receives a unique link. Sharing one link with many students will not work after the first submission.</p>
    </div>
  <?php elseif ($doneRef !== ''): ?>
    <div class="ok-card">
      <h2><i class="fa-solid fa-circle-check" style="color:var(--leaf)"></i> Application received</h2>
      <p>Your Short Courses application has been recorded. Keep this reference for follow-up.</p>
      <div class="ref"><?= csc_h($doneRef) ?></div>
      <p style="color:var(--muted);font-weight:650">Application ID: <?= csc_h($doneUser) ?></p>
      <?php if ($isStaffAdd): ?>
        <p><a href="canada-short-courses-applications.php">Back to applications</a></p>
      <?php else: ?>
        <p style="color:var(--muted);font-weight:650">This private link is now closed and cannot be reused by another student.</p>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <?php if ($error !== ''): ?><div class="err"><?= csc_h($error) ?></div><?php endif; ?>

    <form id="cscForm" method="post" enctype="multipart/form-data" novalidate>
      <?php if ($isStaffAdd): ?><input type="hidden" name="staff_add" value="1"><?php endif; ?>
      <?php if (!$isStaffAdd && $inviteToken !== ''): ?><input type="hidden" name="invite_token" value="<?= csc_h($inviteToken) ?>"><?php endif; ?>
      <input type="hidden" name="passport_saved" id="passport_saved" value="<?= csc_h((string) ($savedPassport['path'] ?? '')) ?>">
      <input type="hidden" name="cv_saved" id="cv_saved" value="<?= csc_h((string) ($savedCv['path'] ?? '')) ?>">
      <input type="hidden" name="academic_saved" id="academic_saved" value="<?= csc_h((string) ($savedAcademic['path'] ?? '')) ?>">
      <input type="hidden" name="passport_saved_name" id="passport_saved_name" value="<?= csc_h((string) ($savedPassport['name'] ?? '')) ?>">
      <input type="hidden" name="cv_saved_name" id="cv_saved_name" value="<?= csc_h((string) ($savedCv['name'] ?? '')) ?>">
      <input type="hidden" name="academic_saved_name" id="academic_saved_name" value="<?= csc_h((string) ($savedAcademic['name'] ?? '')) ?>">

      <section class="section">
        <div class="section-head">
          <div class="step">1</div>
          <div>
            <h2>Applicant information</h2>
            <p>Use the name exactly as it appears in the passport.</p>
          </div>
        </div>
        <div class="grid">
          <div>
            <label class="field req" for="full_name">Full name (as in passport)</label>
            <input id="full_name" name="full_name" required maxlength="200" value="<?= csc_h($p('full_name')) ?>" autocomplete="name">
          </div>
        </div>
        <div class="grid two" style="margin-top:.85rem">
          <div>
            <label class="field" for="date_of_birth">Date of birth</label>
            <input id="date_of_birth" type="date" name="date_of_birth" value="<?= csc_h($p('date_of_birth')) ?>">
          </div>
          <div>
            <label class="field" for="nationality">Nationality</label>
            <input id="nationality" name="nationality" maxlength="120" value="<?= csc_h($p('nationality')) ?>">
          </div>
          <div>
            <label class="field" for="passport_number">Passport number</label>
            <input id="passport_number" name="passport_number" maxlength="80" value="<?= csc_h($p('passport_number')) ?>">
          </div>
          <div>
            <label class="field" for="country_of_residence">Country of residence</label>
            <input id="country_of_residence" name="country_of_residence" maxlength="120" value="<?= csc_h($p('country_of_residence')) ?>">
          </div>
          <div>
            <label class="field req" for="email">Email</label>
            <input id="email" type="email" name="email" required maxlength="150" value="<?= csc_h($p('email')) ?>" autocomplete="email">
          </div>
          <div>
            <label class="field req" for="phone">Phone / WhatsApp</label>
            <input id="phone" name="phone" required maxlength="60" value="<?= csc_h($p('phone')) ?>" autocomplete="tel">
          </div>
        </div>
      </section>

      <section class="section">
        <div class="section-head">
          <div class="step">2</div>
          <div>
            <h2>Preferred trade</h2>
            <p>Choose one trade category, then name the specific course.</p>
          </div>
        </div>
        <div class="choice-grid">
          <?php foreach ($trades as $key => $label): ?>
            <label class="choice">
              <input type="radio" name="trade_category" value="<?= csc_h($key) ?>" required <?= $p('trade_category') === $key ? 'checked' : '' ?>>
              <span><?= csc_h($label) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <div class="grid two" style="margin-top:.9rem">
          <div>
            <label class="field req" for="preferred_course">Preferred specific course</label>
            <input id="preferred_course" name="preferred_course" required maxlength="220" value="<?= csc_h($p('preferred_course')) ?>">
          </div>
          <div>
            <label class="field" for="alternative_course">Alternative course (optional)</label>
            <input id="alternative_course" name="alternative_course" maxlength="220" value="<?= csc_h($p('alternative_course')) ?>">
          </div>
        </div>
      </section>

      <section class="section">
        <div class="section-head">
          <div class="step">3</div>
          <div>
            <h2>Preferred intake</h2>
            <p>Pick the month and year you want to start.</p>
          </div>
        </div>
        <div class="months">
          <?php foreach ($months as $num => $name): ?>
            <label class="month">
              <input type="radio" name="intake_month" value="<?= (int) $num ?>" required <?= (int) $p('intake_month') === (int) $num ? 'checked' : '' ?>>
              <?= csc_h($name) ?>
            </label>
          <?php endforeach; ?>
        </div>
        <div class="grid two" style="margin-top:.9rem">
          <div>
            <label class="field req" for="intake_year">Intake year</label>
            <input id="intake_year" type="number" name="intake_year" min="2024" max="2100" required value="<?= csc_h($p('intake_year', (string) ((int) date('Y') + 1))) ?>">
          </div>
          <div>
            <label class="field" for="preferred_duration">Preferred duration (if known)</label>
            <input id="preferred_duration" name="preferred_duration" maxlength="120" value="<?= csc_h($p('preferred_duration')) ?>" placeholder="e.g. 6 months">
          </div>
        </div>
      </section>

      <section class="section">
        <div class="section-head">
          <div class="step">4</div>
          <div>
            <h2>Education and work experience</h2>
            <p>Share your background so the centre can match the right program.</p>
          </div>
        </div>
        <div class="grid two">
          <div>
            <label class="field" for="highest_education">Highest education level</label>
            <input id="highest_education" name="highest_education" maxlength="220" value="<?= csc_h($p('highest_education')) ?>">
          </div>
          <div>
            <label class="field" for="school_institution">School / institution</label>
            <input id="school_institution" name="school_institution" maxlength="220" value="<?= csc_h($p('school_institution')) ?>">
          </div>
          <div>
            <label class="field" for="year_completed">Year completed</label>
            <input id="year_completed" name="year_completed" maxlength="20" value="<?= csc_h($p('year_completed')) ?>">
          </div>
        </div>
        <div class="checks" style="margin-top:.85rem">
          <label class="check">
            <input type="checkbox" name="has_secondary_certificate" value="1" <?= $checkedPost('has_secondary_certificate') ? 'checked' : '' ?>>
            <span>Secondary school certificate or equivalent available</span>
          </label>
        </div>
        <div style="margin-top:.85rem">
          <label class="field" for="work_experience">Relevant work experience (job, employer and duration)</label>
          <textarea id="work_experience" name="work_experience"><?= csc_h($p('work_experience')) ?></textarea>
        </div>
      </section>

      <section class="section">
        <div class="section-head">
          <div class="step">5</div>
          <div>
            <h2>English language and accommodation</h2>
            <p>English test certificate is not required; conversational ability may be assessed.</p>
          </div>
        </div>
        <div class="checks">
          <label class="check">
            <input type="checkbox" name="english_conversational" value="1" <?= $checkedPost('english_conversational') ? 'checked' : '' ?>>
            <span>I can communicate in conversational English and follow safety instructions.</span>
          </label>
          <label class="check">
            <input type="checkbox" name="english_assessment" value="1" <?= $checkedPost('english_assessment') ? 'checked' : '' ?>>
            <span>I would like an English conversation assessment if required.</span>
          </label>
        </div>
        <div class="choice-grid" style="margin-top:.85rem">
          <label class="choice">
            <input type="radio" name="accommodation" value="requested" required <?= $p('accommodation') === 'requested' ? 'checked' : '' ?>>
            <span>Accommodation requested</span>
          </label>
          <label class="choice">
            <input type="radio" name="accommodation" value="own" <?= $p('accommodation') === 'own' ? 'checked' : '' ?>>
            <span>I will arrange my own accommodation</span>
          </label>
        </div>
      </section>

      <section class="section">
        <div class="section-head">
          <div class="step">6</div>
          <div>
            <h2>Supporting documents</h2>
            <p>Files upload and save immediately. You can replace a file anytime before submit.</p>
          </div>
        </div>
        <div class="docs">
          <?php
          $docCards = [
              ['passport', 'Passport biodata page', 'Clear scan or photo of the passport biodata page.', 'fa-passport', $savedPassport],
              ['cv', 'CV / work evidence', 'CV or evidence of relevant work experience.', 'fa-file-lines', $savedCv],
              ['academic', 'Academic documents', 'Secondary school certificate or equivalent academic records.', 'fa-graduation-cap', $savedAcademic],
          ];
          foreach ($docCards as [$field, $title, $hint, $icon, $saved]):
              $has = trim((string) ($saved['path'] ?? '')) !== '';
          ?>
          <div class="doc" data-doc="<?= csc_h($field) ?>">
            <div class="doc-ico"><i class="fa-solid <?= csc_h($icon) ?>"></i></div>
            <strong><?= csc_h($title) ?> *</strong>
            <p class="hint"><?= csc_h($hint) ?></p>
            <div class="zone<?= $has ? ' is-saved' : '' ?>" id="<?= csc_h($field) ?>Zone" tabindex="0" role="button" aria-label="Upload <?= csc_h($title) ?>">
              <div class="zone-inner" id="<?= csc_h($field) ?>ZoneInner">
                <?php if ($has): ?>
                  <div class="zt"><i class="fa-solid fa-circle-check"></i> Saved</div>
                  <div class="zs"><?= csc_h((string) ($saved['name'] !== '' ? $saved['name'] : 'Document ready')) ?></div>
                <?php else: ?>
                  <div class="zt"><i class="fa-solid fa-cloud-arrow-up"></i> Tap or drop file</div>
                  <div class="zs">PDF, Word, JPG, PNG · max 8 MB</div>
                <?php endif; ?>
              </div>
              <input type="file" id="<?= csc_h($field) ?>Input" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx">
            </div>
            <div class="progress" id="<?= csc_h($field) ?>Progress"><span></span></div>
            <div class="chip<?= $has ? ' show' : '' ?>" id="<?= csc_h($field) ?>Chip">
              <span id="<?= csc_h($field) ?>ChipName"><?= csc_h((string) ($saved['name'] ?? '')) ?></span>
              <button type="button" data-clear="<?= csc_h($field) ?>">Replace</button>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <div style="margin-top:.95rem">
          <label class="field" for="personal_statement">Personal statement (optional)</label>
          <textarea id="personal_statement" name="personal_statement" placeholder="Explain training goals and experience"><?= csc_h($p('personal_statement')) ?></textarea>
        </div>
      </section>

      <section class="section">
        <div class="section-head">
          <div class="step">7</div>
          <div>
            <h2>Applicant declaration</h2>
            <p>Review and submit when your documents are saved.</p>
          </div>
        </div>
        <div class="decl">
          I confirm that the information provided is accurate and authorize Parrot to share this application and relevant documents with the training institution for admission assessment. Admission, course availability and intake dates are subject to institutional confirmation.
        </div>
        <label class="decl-check" id="declarationBox" for="declaration_agreed">
          <input type="checkbox" id="declaration_agreed" name="declaration_agreed" value="1" required <?= $checkedPost('declaration_agreed') ? 'checked' : '' ?>>
          <span>I have read and agree to this declaration *</span>
        </label>
        <div class="submit-wrap">
          <button type="submit" id="cscSubmit">Submit Short Courses application</button>
        </div>
      </section>
    </form>
    <div class="save-toast" id="cscToast">Document saved</div>
  <?php endif; ?>

  <img class="letter-footer" src="assets/qatar-contract/letter-footer.png" alt="Providing Best Study and Travel Abroad Services">
</div>
<?php if (!$accessBlocked && $doneRef === ''): ?>
<script>
(() => {
  const form = document.getElementById('cscForm');
  if (!form) return;
  const toast = document.getElementById('cscToast');
  const isStaff = <?= $isStaffAdd ? 'true' : 'false' ?>;
  const inviteToken = <?= json_encode($inviteToken, JSON_UNESCAPED_SLASHES) ?>;
  const fields = ['passport', 'cv', 'academic'];
  const labels = { passport: 'Passport', cv: 'CV', academic: 'Academic documents' };

  function showToast(msg, isErr) {
    toast.textContent = msg;
    toast.classList.toggle('err', !!isErr);
    toast.classList.add('show');
    clearTimeout(showToast._t);
    showToast._t = setTimeout(() => toast.classList.remove('show'), 2200);
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }

  function setSaved(field, path, name) {
    document.getElementById(field + '_saved').value = path || '';
    document.getElementById(field + '_saved_name').value = name || '';
    const zone = document.getElementById(field + 'Zone');
    const inner = document.getElementById(field + 'ZoneInner');
    const chip = document.getElementById(field + 'Chip');
    const chipName = document.getElementById(field + 'ChipName');
    if (path) {
      zone.classList.add('is-saved');
      inner.innerHTML = `<div class="zt"><i class="fa-solid fa-circle-check"></i> Saved</div><div class="zs">${escapeHtml(name || 'Document ready')}</div>`;
      chipName.textContent = name || 'Document ready';
      chip.classList.add('show');
    } else {
      zone.classList.remove('is-saved');
      inner.innerHTML = `<div class="zt"><i class="fa-solid fa-cloud-arrow-up"></i> Tap or drop file</div><div class="zs">PDF, Word, JPG, PNG · max 8 MB</div>`;
      chip.classList.remove('show');
      chipName.textContent = '';
    }
  }

  function uploadFile(file, field, onProgress) {
    return new Promise((resolve, reject) => {
      const fd = new FormData();
      fd.append('file', file);
      fd.append('field', field);
      if (isStaff) fd.append('staff_add', '1');
      if (inviteToken) fd.append('invite_token', inviteToken);
      const xhr = new XMLHttpRequest();
      xhr.open('POST', 'canada_short_courses_upload.php');
      xhr.timeout = 120000;
      if (xhr.upload && typeof onProgress === 'function') {
        xhr.upload.onprogress = (ev) => {
          if (ev.lengthComputable && ev.total > 0) onProgress(Math.round((ev.loaded / ev.total) * 100));
        };
      }
      xhr.onload = () => {
        let data;
        try { data = JSON.parse(xhr.responseText || '{}'); } catch (e) { reject(new Error('Upload failed')); return; }
        if (!data.success) { reject(new Error(data.message || 'Upload failed')); return; }
        resolve(data);
      };
      xhr.ontimeout = () => reject(new Error('Upload timed out'));
      xhr.onerror = () => reject(new Error('Network error during upload'));
      xhr.send(fd);
    });
  }

  function wireField(field) {
    const zone = document.getElementById(field + 'Zone');
    const input = document.getElementById(field + 'Input');
    const progress = document.getElementById(field + 'Progress');
    const bar = progress.querySelector('span');
    const openPicker = () => input.click();
    zone.addEventListener('click', openPicker);
    zone.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openPicker(); }
    });
    zone.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('dragover'); });
    zone.addEventListener('dragleave', () => zone.classList.remove('dragover'));
    zone.addEventListener('drop', (e) => {
      e.preventDefault();
      zone.classList.remove('dragover');
      if (e.dataTransfer.files?.length) handleFile(e.dataTransfer.files[0]);
    });
    input.addEventListener('change', () => {
      if (input.files?.length) handleFile(input.files[0]);
      input.value = '';
    });
    document.querySelector(`[data-clear="${field}"]`)?.addEventListener('click', (e) => {
      e.stopPropagation();
      setSaved(field, '', '');
      showToast(labels[field] + ' ready to replace');
    });

    async function handleFile(file) {
      if (!file) return;
      if (file.size > 8 * 1024 * 1024) {
        showToast('Each document must be 8 MB or smaller', true);
        return;
      }
      const defaultHtml = document.getElementById(field + 'ZoneInner').innerHTML;
      progress.style.display = 'block';
      bar.style.width = '0%';
      document.getElementById(field + 'ZoneInner').innerHTML =
        `<div class="zt"><i class="fa-solid fa-spinner fa-spin"></i> Uploading… 0%</div><div class="zs">${escapeHtml(file.name)}</div>`;
      try {
        const res = await uploadFile(file, field, (pct) => {
          bar.style.width = pct + '%';
          document.getElementById(field + 'ZoneInner').innerHTML =
            `<div class="zt"><i class="fa-solid fa-spinner fa-spin"></i> Uploading… ${pct}%</div><div class="zs">${escapeHtml(file.name)}</div>`;
        });
        bar.style.width = '100%';
        setSaved(field, res.file_path, res.original_name || file.name);
        showToast(labels[field] + ' saved');
        setTimeout(() => { progress.style.display = 'none'; bar.style.width = '0%'; }, 500);
      } catch (err) {
        document.getElementById(field + 'ZoneInner').innerHTML =
          `<div class="zt" style="color:#991b1b">${escapeHtml(err.message || 'Upload failed')}</div>`;
        showToast(err.message || 'Upload failed', true);
        setTimeout(() => {
          document.getElementById(field + 'ZoneInner').innerHTML = defaultHtml;
          progress.style.display = 'none';
          bar.style.width = '0%';
        }, 2800);
      }
    }
  }

  fields.forEach(wireField);

  const agree = document.getElementById('declaration_agreed');
  const agreeBox = document.getElementById('declarationBox');
  agree?.addEventListener('change', () => agreeBox?.classList.remove('is-error'));

  form.addEventListener('submit', (e) => {
    const missing = fields.filter((f) => !document.getElementById(f + '_saved').value);
    if (missing.length) {
      e.preventDefault();
      showToast('Please upload passport, CV, and academic documents', true);
      document.getElementById(missing[0] + 'Zone')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    if (!agree || !agree.checked) {
      e.preventDefault();
      agreeBox?.classList.add('is-error');
      showToast('Please confirm and agree to the declaration', true);
      agreeBox?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    const btn = document.getElementById('cscSubmit');
    btn.disabled = true;
    btn.textContent = 'Submitting…';
  });
})();
</script>
<?php endif; ?>
</body>
</html>
