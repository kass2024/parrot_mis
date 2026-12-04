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
        $dobSql = $dob !== '' ? $dob : null;

        $passport = csc_store_upload($_FILES['passport_file'] ?? [], 'passport');
        $cv = csc_store_upload($_FILES['cv_file'] ?? [], 'cv');
        $academic = csc_store_upload($_FILES['academic_file'] ?? [], 'academic');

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
        }

        $doneRef = $reference;
        $doneUser = $userId;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$p = static function (string $key, string $default = '') : string {
    return trim((string) ($_POST[$key] ?? $default));
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Canada Short Courses — Career Technical Centre | Parrot Canada</title>
<style>
@import url("https://fonts.googleapis.com/css2?family=Manrope:wght@500;600;700;800&display=swap");
:root {
  --green:#1b4332; --mid:#2d6a4f; --ink:#122018; --muted:#5c6b63; --line:#d7e0da;
  --bg:#f3f6f4; --red:#b42318; --soft:#eef6f1;
}
* { box-sizing:border-box; }
body { margin:0; font-family:Manrope,"Segoe UI",system-ui,sans-serif; background:var(--bg); color:var(--ink); }
.wrap { max-width:980px; margin:0 auto; padding:1.2rem 1rem 3rem; }
.letterhead { display:block; width:100%; height:auto; margin:0 0 14px; border-radius:12px; overflow:hidden; box-shadow:0 10px 28px rgba(18,32,24,.08); }
.letter-footer { display:block; width:100%; height:auto; margin:18px 0 0; border-radius:12px; }
.hero {
  background:linear-gradient(145deg,#143326,#1b4332 48%,#2d6a4f); color:#fff;
  border-radius:18px; padding:1.35rem 1.4rem 1.2rem; box-shadow:0 16px 36px rgba(20,51,38,.16);
}
.kicker {
  display:inline-block; background:rgba(255,255,255,.14); border-radius:999px;
  padding:.3rem .72rem; font-size:.72rem; font-weight:800; letter-spacing:.06em; text-transform:uppercase;
}
.hero h1 { margin:.55rem 0 0; font-size:clamp(1.35rem,2.8vw,1.9rem); letter-spacing:-.03em; }
.hero p { margin:.55rem 0 0; color:rgba(255,255,255,.92); line-height:1.5; max-width:70ch; font-weight:600; }
.card {
  background:#fff; border:1px solid #e4ebe6; border-radius:18px; padding:1.25rem 1.3rem 1.35rem;
  margin-top:1rem; box-shadow:0 10px 28px rgba(18,32,24,.05);
}
h2 { margin:0 0 .35rem; font-size:1.05rem; color:var(--green); }
.note { margin:0 0 1rem; color:var(--muted); font-size:.9rem; font-weight:650; }
.grid { display:grid; gap:.9rem 1rem; }
@media (min-width:760px){ .grid.two{grid-template-columns:1fr 1fr;} .grid.three{grid-template-columns:1fr 1fr 1fr;} }
label { display:block; margin:0 0 .35rem; font-size:.8rem; font-weight:800; color:#1c2b23; letter-spacing:.02em; text-transform:uppercase; }
label.req::after { content:" *"; color:var(--red); }
input, select, textarea {
  width:100%; border:1.5px solid var(--line); border-radius:10px; padding:11px 12px;
  font:650 14.5px Manrope,sans-serif; color:var(--ink); background:#fbfcfb;
}
textarea { min-height:96px; resize:vertical; }
input:focus, select:focus, textarea:focus { outline:none; border-color:var(--green); box-shadow:0 0 0 4px rgba(27,67,50,.12); background:#fff; }
.choice-grid { display:grid; gap:.55rem; }
@media (min-width:760px){ .choice-grid{grid-template-columns:1fr 1fr;} }
.choice {
  display:flex; gap:.65rem; align-items:flex-start; border:1.5px solid var(--line); border-radius:12px;
  padding:.8rem .85rem; background:#fff; cursor:pointer;
}
.choice:hover { border-color:#b7c7bd; }
.choice:has(input:checked) { border-color:var(--green); background:var(--soft); box-shadow:0 0 0 3px rgba(27,67,50,.08); }
.choice input { width:17px; height:17px; margin-top:2px; accent-color:var(--green); flex:0 0 auto; }
.months { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:.45rem; }
@media (max-width:640px){ .months{grid-template-columns:repeat(2,minmax(0,1fr));} }
.month {
  border:1.5px solid var(--line); border-radius:10px; padding:.55rem .4rem; text-align:center;
  font:800 12px Manrope,sans-serif; cursor:pointer; background:#fff;
}
.month:has(input:checked) { border-color:var(--green); background:var(--soft); color:var(--green); }
.month input { display:none; }
.checks { display:grid; gap:.45rem; margin-top:.35rem; }
.check { display:flex; gap:.55rem; align-items:flex-start; font-weight:650; color:#24362c; }
.check input { margin-top:3px; accent-color:var(--green); }
.docs { display:grid; gap:.75rem; }
@media (min-width:760px){ .docs{grid-template-columns:1fr 1fr 1fr;} }
.doc { border:1.5px solid var(--line); border-radius:14px; padding:1rem .95rem; background:#fbfcfb; min-height:150px; }
.doc strong { display:block; color:var(--green); }
.doc p { margin:.35rem 0 .8rem; color:var(--muted); font-size:.82rem; font-weight:650; line-height:1.4; }
.file-btn {
  position:relative; display:inline-flex; align-items:center; justify-content:center; min-height:40px;
  padding:0 14px; border-radius:8px; border:1.5px solid var(--green); color:var(--green);
  background:#fff; font-size:.84rem; font-weight:800; cursor:pointer;
}
.file-btn input { position:absolute; inset:0; opacity:0; cursor:pointer; }
.file-name { display:block; margin-top:.5rem; font-size:.78rem; color:var(--muted); word-break:break-word; }
.file-name.is-set { color:var(--green); font-weight:750; }
button[type=submit] {
  width:100%; margin-top:1.15rem; background:var(--green); color:#fff; border:0; border-radius:11px;
  height:52px; font:800 1rem Manrope,sans-serif; cursor:pointer;
}
button[type=submit]:hover { background:#143326; }
.err { background:#fef2f2; border:1px solid #fecaca; color:#991b1b; border-radius:12px; padding:.9rem 1rem; margin-top:1rem; font-weight:750; }
.ok { text-align:center; }
.ref { font-family:ui-monospace,Consolas,monospace; background:#f4f7f5; padding:.8rem 1rem; border-radius:8px; display:inline-block; margin:.5rem 0; font-weight:800; }
.decl { background:var(--soft); border:1px solid #c8e6d3; border-radius:12px; padding:.9rem 1rem; color:#24362c; font-weight:650; line-height:1.5; }
</style>
</head>
<body>
<div class="wrap">
  <img class="letterhead" src="assets/qatar-contract/letterhead.png" alt="Parrot Canada Visa Consultant Company">

  <div class="hero">
    <span class="kicker">Canada · Short courses · Career Technical Centre</span>
    <h1>Short Courses Admission Application Form</h1>
    <p>Canada | Monthly intakes | Private one-time link. Passport, CV, and academic documents are required. This form keeps admission records only — no approval email is sent.</p>
  </div>

  <?php if ($accessBlocked): ?>
    <div class="card ok">
      <h2>Private one-time link required</h2>
      <p><?= csc_h($accessMessage) ?></p>
      <p style="color:var(--muted);font-weight:650;margin-top:.8rem">Each student receives a unique link. Sharing one link with many students will not work after the first submission.</p>
    </div>
  <?php elseif ($doneRef !== ''): ?>
    <div class="card ok">
      <h2>Application received</h2>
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

    <form class="card" method="post" enctype="multipart/form-data">
      <?php if ($isStaffAdd): ?><input type="hidden" name="staff_add" value="1"><?php endif; ?>
      <?php if (!$isStaffAdd && $inviteToken !== ''): ?><input type="hidden" name="invite_token" value="<?= csc_h($inviteToken) ?>"><?php endif; ?>

      <h2>1. Applicant information</h2>
      <p class="note">Use the name exactly as it appears in the passport.</p>
      <div class="grid">
        <div>
          <label class="req" for="full_name">Full name (as in passport)</label>
          <input id="full_name" name="full_name" required maxlength="200" value="<?= csc_h($p('full_name')) ?>">
        </div>
      </div>
      <div class="grid two" style="margin-top:.9rem">
        <div>
          <label for="date_of_birth">Date of birth</label>
          <input id="date_of_birth" type="date" name="date_of_birth" value="<?= csc_h($p('date_of_birth')) ?>">
        </div>
        <div>
          <label for="nationality">Nationality</label>
          <input id="nationality" name="nationality" maxlength="120" value="<?= csc_h($p('nationality')) ?>">
        </div>
        <div>
          <label for="passport_number">Passport number</label>
          <input id="passport_number" name="passport_number" maxlength="80" value="<?= csc_h($p('passport_number')) ?>">
        </div>
        <div>
          <label for="country_of_residence">Country of residence</label>
          <input id="country_of_residence" name="country_of_residence" maxlength="120" value="<?= csc_h($p('country_of_residence')) ?>">
        </div>
        <div>
          <label class="req" for="email">Email</label>
          <input id="email" type="email" name="email" required maxlength="150" value="<?= csc_h($p('email')) ?>">
        </div>
        <div>
          <label class="req" for="phone">Phone / WhatsApp</label>
          <input id="phone" name="phone" required maxlength="60" value="<?= csc_h($p('phone')) ?>">
        </div>
      </div>

      <h2 style="margin-top:1.4rem">2. Select your preferred trade</h2>
      <p class="note">Tick one trade category, then name the specific course.</p>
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
          <label class="req" for="preferred_course">Preferred specific course</label>
          <input id="preferred_course" name="preferred_course" required maxlength="220" value="<?= csc_h($p('preferred_course')) ?>">
        </div>
        <div>
          <label for="alternative_course">Alternative course (optional)</label>
          <input id="alternative_course" name="alternative_course" maxlength="220" value="<?= csc_h($p('alternative_course')) ?>">
        </div>
      </div>

      <h2 style="margin-top:1.4rem">3. Select your preferred intake</h2>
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
          <label class="req" for="intake_year">Intake year</label>
          <input id="intake_year" type="number" name="intake_year" min="2024" max="2100" required value="<?= csc_h($p('intake_year', (string) ((int) date('Y') + 1))) ?>">
        </div>
        <div>
          <label for="preferred_duration">Preferred duration (if known)</label>
          <input id="preferred_duration" name="preferred_duration" maxlength="120" value="<?= csc_h($p('preferred_duration')) ?>" placeholder="e.g. 6 months">
        </div>
      </div>

      <h2 style="margin-top:1.4rem">4. Education and work experience</h2>
      <div class="grid two">
        <div>
          <label for="highest_education">Highest education level</label>
          <input id="highest_education" name="highest_education" maxlength="220" value="<?= csc_h($p('highest_education')) ?>">
        </div>
        <div>
          <label for="school_institution">School / institution</label>
          <input id="school_institution" name="school_institution" maxlength="220" value="<?= csc_h($p('school_institution')) ?>">
        </div>
        <div>
          <label for="year_completed">Year completed</label>
          <input id="year_completed" name="year_completed" maxlength="20" value="<?= csc_h($p('year_completed')) ?>">
        </div>
      </div>
      <div class="checks">
        <label class="check">
          <input type="checkbox" name="has_secondary_certificate" value="1" <?= isset($_POST['has_secondary_certificate']) ? 'checked' : '' ?>>
          <span>Secondary school certificate or equivalent available</span>
        </label>
      </div>
      <div style="margin-top:.8rem">
        <label for="work_experience">Relevant work experience (job, employer and duration)</label>
        <textarea id="work_experience" name="work_experience"><?= csc_h($p('work_experience')) ?></textarea>
      </div>

      <h2 style="margin-top:1.4rem">5. English language and accommodation</h2>
      <div class="checks">
        <label class="check">
          <input type="checkbox" name="english_conversational" value="1" <?= isset($_POST['english_conversational']) ? 'checked' : '' ?>>
          <span>I can communicate in conversational English and follow safety instructions.</span>
        </label>
        <label class="check">
          <input type="checkbox" name="english_assessment" value="1" <?= isset($_POST['english_assessment']) ? 'checked' : '' ?>>
          <span>I would like an English conversation assessment if required.</span>
        </label>
      </div>
      <p class="note">English test certificate is not required; conversational ability may be assessed.</p>
      <div class="choice-grid">
        <label class="choice">
          <input type="radio" name="accommodation" value="requested" required <?= $p('accommodation') === 'requested' ? 'checked' : '' ?>>
          <span>Accommodation requested</span>
        </label>
        <label class="choice">
          <input type="radio" name="accommodation" value="own" <?= $p('accommodation') === 'own' ? 'checked' : '' ?>>
          <span>I will arrange my own accommodation</span>
        </label>
      </div>

      <h2 style="margin-top:1.4rem">6. Supporting documents</h2>
      <p class="note">Attach passport, CV, and academic documents (required).</p>
      <div class="docs">
        <div class="doc">
          <strong>Passport biodata page *</strong>
          <p>Clear scan or photo of the passport biodata page.</p>
          <label class="file-btn">Choose file<input type="file" name="passport_file" required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" onchange="this.parentElement.nextElementSibling.textContent=this.files[0]?this.files[0].name:'No file chosen'; this.parentElement.nextElementSibling.classList.toggle('is-set',!!this.files[0])"></label>
          <span class="file-name">No file chosen</span>
        </div>
        <div class="doc">
          <strong>CV / work evidence *</strong>
          <p>CV or evidence of relevant work experience.</p>
          <label class="file-btn">Choose file<input type="file" name="cv_file" required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" onchange="this.parentElement.nextElementSibling.textContent=this.files[0]?this.files[0].name:'No file chosen'; this.parentElement.nextElementSibling.classList.toggle('is-set',!!this.files[0])"></label>
          <span class="file-name">No file chosen</span>
        </div>
        <div class="doc">
          <strong>Academic documents *</strong>
          <p>Secondary school certificate or equivalent academic records.</p>
          <label class="file-btn">Choose file<input type="file" name="academic_file" required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" onchange="this.parentElement.nextElementSibling.textContent=this.files[0]?this.files[0].name:'No file chosen'; this.parentElement.nextElementSibling.classList.toggle('is-set',!!this.files[0])"></label>
          <span class="file-name">No file chosen</span>
        </div>
      </div>
      <div style="margin-top:.9rem">
        <label for="personal_statement">Personal statement (optional)</label>
        <textarea id="personal_statement" name="personal_statement" placeholder="Explain training goals and experience"><?= csc_h($p('personal_statement')) ?></textarea>
      </div>

      <h2 style="margin-top:1.4rem">7. Applicant declaration</h2>
      <div class="decl">
        I confirm that the information provided is accurate and authorize Parrot to share this application and relevant documents with the training institution for admission assessment. Admission, course availability and intake dates are subject to institutional confirmation.
      </div>

      <button type="submit">Submit Short Courses application</button>
    </form>
  <?php endif; ?>

  <img class="letter-footer" src="assets/qatar-contract/letter-footer.png" alt="Providing Best Study and Travel Abroad Services">
</div>
</body>
</html>
