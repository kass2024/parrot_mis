<?php
declare(strict_types=1);

$isStaffAdd = (string) ($_GET['staff'] ?? $_POST['staff_add'] ?? '') === '1';

if ($isStaffAdd) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
} else {
    if (session_status() === PHP_SESSION_NONE) {
        session_name('BBLS_C16_FORM');
        session_start();
    }
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/bbls_c16_schema.php';
if ($isStaffAdd) {
    require_once __DIR__ . '/helpers/role.php';
}
bbls_c16_ensure_schema($conn);

if ($isStaffAdd) {
    $adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
    if ($adminId <= 0) {
        header('Location: admin-login.php');
        exit;
    }
}

function bbls_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function bbls_post(string $key, string $default = ''): string
{
    return trim((string) ($_POST[$key] ?? $default));
}

function bbls_upper(string $value, int $max): string
{
    $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
    if (function_exists('mb_strtoupper')) {
        $value = mb_strtoupper($value, 'UTF-8');
    } else {
        $value = strtoupper($value);
    }
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max);
    }

    return substr($value, 0, $max);
}

$error = '';
$doneRef = '';
$doneUser = '';
$doneEmail = '';
$mailSent = false;
$applicantMailSent = false;
$notifyCandidateChosen = true;
$proofTypes = bbls_c16_french_proof_types();
$programTitle = bbls_c16_program_title();

if (!$isStaffAdd && isset($_GET['new']) && (string) $_GET['new'] === '1') {
    $_SESSION['bbls_user_id'] = 'bbls_' . bin2hex(random_bytes(6)) . '_' . time();
    header('Location: bbls-c16-application.php');
    exit;
}

if (!$isStaffAdd) {
    $resumeId = trim((string) ($_GET['id'] ?? ''));
    if ($resumeId !== '' && preg_match('/^bbls_[a-zA-Z0-9_]+$/', $resumeId)) {
        $_SESSION['bbls_user_id'] = $resumeId;
    }
    if (empty($_SESSION['bbls_user_id']) || !preg_match('/^bbls_[a-zA-Z0-9_]+$/', (string) $_SESSION['bbls_user_id'])) {
        $_SESSION['bbls_user_id'] = 'bbls_' . bin2hex(random_bytes(6)) . '_' . time();
    }
    $userId = (string) $_SESSION['bbls_user_id'];
    $st = $conn->prepare('SELECT reference_id, email FROM bbls_c16_applications WHERE user_id = ? LIMIT 1');
    if ($st) {
        $st->bind_param('s', $userId);
        $st->execute();
        $existing = $st->get_result()->fetch_assoc();
        $st->close();
        if ($existing) {
            $doneRef = (string) $existing['reference_id'];
            $doneUser = $userId;
            $doneEmail = (string) ($existing['email'] ?? '');
        }
    }
} else {
    $userId = 'bbls_staff_' . bin2hex(random_bytes(6)) . '_' . time();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $doneRef === '') {
    try {
        $title = bbls_upper(bbls_post('title'), 30);
        $firstName = bbls_upper(bbls_post('first_name'), 120);
        $lastName = bbls_upper(bbls_post('last_name'), 120);
        $gender = bbls_post('gender');
        $dob = bbls_post('date_of_birth');
        $nationality = bbls_upper(bbls_post('nationality'), 80);
        $phone = bbls_post('phone');
        $whatsapp = bbls_post('whatsapp');
        $email = filter_var(trim(bbls_post('email')), FILTER_VALIDATE_EMAIL);
        $address = bbls_upper(bbls_post('address'), 1000);
        $frenchProofType = bbls_post('french_proof_type');
        $declare = (string) ($_POST['declare'] ?? '') === '1';

        if ($lastName === '' || $firstName === '') {
            throw new RuntimeException('Enter your first and last name.');
        }
        if (!in_array($gender, ['Male', 'Female', 'Other'], true)) {
            throw new RuntimeException('Choose a gender.');
        }
        $dobObj = DateTime::createFromFormat('Y-m-d', $dob);
        if (!$dobObj || $dobObj->format('Y-m-d') !== $dob || $dobObj > new DateTime('today')) {
            throw new RuntimeException('Enter a valid date of birth.');
        }
        if ($nationality === '') {
            throw new RuntimeException('Enter your nationality.');
        }
        if ($phone === '' || strlen($phone) > 40) {
            throw new RuntimeException('Enter a phone number.');
        }
        if (strlen($whatsapp) > 80) {
            throw new RuntimeException('WhatsApp number is too long.');
        }
        if ($email === false) {
            throw new RuntimeException('Enter a valid email address.');
        }
        if ($address === '') {
            throw new RuntimeException('Enter your address.');
        }
        if (!isset($proofTypes[$frenchProofType])) {
            throw new RuntimeException('Select how you prove French language proficiency.');
        }
        if (!$declare) {
            throw new RuntimeException('Confirm the declaration before submitting.');
        }

        $cv = bbls_c16_store_upload($_FILES['cv'] ?? null, 'cv', ['pdf'], true);
        $passport = bbls_c16_store_upload($_FILES['passport'] ?? null, 'passport', ['pdf'], true);
        $photo = bbls_c16_store_upload($_FILES['photo'] ?? null, 'photo', ['jpg', 'jpeg', 'png'], true);
        $french = bbls_c16_store_upload($_FILES['french'] ?? null, 'french', ['pdf'], true);

        $reference = 'BBLS-C16-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $source = $isStaffAdd ? 'staff' : 'public';
        $emailStr = (string) $email;
        $dobSql = $dobObj->format('Y-m-d');

        $stmt = $conn->prepare(
            'INSERT INTO bbls_c16_applications
            (user_id, reference_id, title, first_name, last_name, gender, date_of_birth, nationality,
             phone, whatsapp, email, address, french_proof_type, cv_file, passport_file, photo_file, french_file, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            throw new RuntimeException('Could not save the application.');
        }
        $stmt->bind_param(
            'ssssssssssssssssss',
            $userId,
            $reference,
            $title,
            $firstName,
            $lastName,
            $gender,
            $dobSql,
            $nationality,
            $phone,
            $whatsapp,
            $emailStr,
            $address,
            $frenchProofType,
            $cv,
            $passport,
            $photo,
            $french,
            $source
        );
        if (!$stmt->execute()) {
            $dbError = $stmt->error;
            $stmt->close();
            if (str_contains($dbError, 'Duplicate')) {
                throw new RuntimeException('This application was already submitted.');
            }
            throw new RuntimeException('Could not save the application. Please try again.');
        }
        $stmt->close();

        $notifyCandidate = (string) ($_POST['notify_candidate'] ?? '') === '1';
        $notifyCandidateChosen = $notifyCandidate;
        $emailResult = bbls_c16_email_application_copy(
            [
                'Program' => $programTitle,
                'Reference' => $reference,
                'Application ID' => $userId,
                'Title' => $title,
                'First name' => $firstName,
                'Last name' => $lastName,
                'Gender' => $gender,
                'Date of birth' => $dobSql,
                'Nationality' => $nationality,
                'Phone' => $phone,
                'WhatsApp' => $whatsapp,
                'Email' => $emailStr,
                'Address' => $address,
                'French proof type' => $proofTypes[$frenchProofType],
                'Source' => $source === 'staff' ? 'Added by staff' : 'Public form',
                'Submitted' => date('Y-m-d H:i'),
            ],
            [
                'cv' => $cv,
                'passport' => $passport,
                'photo' => $photo,
                'french' => $french,
            ],
            $notifyCandidate
        );
        $doneRef = $reference;
        $doneUser = $userId;
        $doneEmail = $emailStr;
        $mailSent = !empty($emailResult['office']['ok']);
        $applicantMailSent = $notifyCandidate && !empty($emailResult['applicant']['ok']);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$v = static function (string $key): string {
    return bbls_h(trim((string) ($_POST[$key] ?? '')));
};
$checked = static function (string $key, string $expect): string {
    return (string) ($_POST[$key] ?? '') === $expect ? ' checked' : '';
};
$selected = static function (string $key, string $expect): string {
    return (string) ($_POST[$key] ?? '') === $expect ? ' selected' : '';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= bbls_h($programTitle) ?></title>
<style>
  :root {
    --ink:#0f172a;
    --muted:#475569;
    --line:#cbd5e1;
    --deep:#0b3a5b;
    --accent:#c45c26;
    --soft:#f1f5f9;
    --ok:#065f46;
    --err:#991b1b;
  }
  * { box-sizing:border-box; }
  body {
    margin:0;
    background:linear-gradient(180deg,#e8eef3 0%,#f8fafc 45%,#fff 100%);
    color:var(--ink);
    font-family:"Segoe UI",system-ui,-apple-system,sans-serif;
    -webkit-text-size-adjust:100%;
  }
  .wrap { max-width:760px; margin:0 auto; padding:12px 12px 40px; }
  .hero {
    background:linear-gradient(135deg,#0b3a5b 0%,#14532d 70%);
    color:#fff; border-radius:18px; padding:18px 16px 16px; margin-bottom:14px;
    box-shadow:0 14px 28px rgba(11,58,91,.18);
  }
  .hero .eyebrow { margin:0 0 6px; font-size:.72rem; letter-spacing:.08em; text-transform:uppercase; opacity:.85; font-weight:700; }
  .hero h1 { margin:0; font-size:clamp(1.05rem,4.2vw,1.35rem); line-height:1.25; font-weight:800; }
  .hero p { margin:10px 0 0; font-size:.9rem; opacity:.92; line-height:1.45; }
  .card {
    background:#fff; border:1px solid var(--line); border-radius:18px;
    padding:16px; margin-bottom:12px; box-shadow:0 8px 20px rgba(15,23,42,.04);
  }
  .card h2 {
    margin:0 0 12px; font-size:.95rem; letter-spacing:.04em; text-transform:uppercase;
    color:var(--deep); font-weight:800;
  }
  .grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
  .field { display:flex; flex-direction:column; gap:6px; }
  .field.full { grid-column:1 / -1; }
  label { font-size:.82rem; font-weight:700; color:var(--ink); }
  .hint { font-size:.75rem; color:var(--muted); font-weight:500; line-height:1.35; }
  input, select, textarea {
    width:100%; border:1px solid var(--line); border-radius:12px; padding:12px 12px;
    font:16px/1.35 "Segoe UI",system-ui,sans-serif; background:#fff; color:var(--ink);
  }
  textarea { min-height:96px; resize:vertical; }
  input:focus, select:focus, textarea:focus {
    outline:2px solid rgba(11,58,91,.25); border-color:var(--deep);
  }
  .radio-stack { display:flex; flex-direction:column; gap:8px; }
  .radio-stack label {
    display:flex; gap:10px; align-items:flex-start; padding:12px;
    border:1px solid var(--line); border-radius:12px; background:var(--soft); font-weight:600; font-size:.88rem;
  }
  .radio-stack input { width:18px; height:18px; margin-top:2px; flex:0 0 auto; }
  .docs { display:flex; flex-direction:column; gap:12px; }
  .doc {
    border:1px dashed #94a3b8; border-radius:14px; padding:14px; background:#f8fafc;
  }
  .doc strong { display:block; margin-bottom:4px; font-size:.92rem; }
  .doc .hint { margin-bottom:10px; }
  .file-btn {
    position:relative; display:inline-flex; align-items:center; justify-content:center;
    min-height:44px; padding:0 14px; border-radius:12px; border:0; background:var(--deep); color:#fff;
    font-weight:700; font-size:.9rem; cursor:pointer; width:100%; max-width:280px;
  }
  .file-btn input { position:absolute; inset:0; opacity:0; cursor:pointer; }
  .file-name { display:block; margin-top:8px; font-size:.8rem; color:var(--muted); word-break:break-word; }
  .file-name.is-set { color:var(--deep); font-weight:700; }
  .rules {
    background:#fff7ed; border:1px solid #fdba74; border-radius:14px; padding:12px 14px;
    font-size:.86rem; line-height:1.45; color:#9a3412;
  }
  .rules ol { margin:8px 0 0; padding-left:1.2rem; }
  .rules li { margin:0 0 6px; }
  .declare {
    display:grid; grid-template-columns:22px 1fr; gap:10px; align-items:start;
    padding:12px; border:1px solid var(--line); border-radius:12px; background:var(--soft);
    font-size:.88rem; line-height:1.4;
  }
  .declare input { width:18px; height:18px; margin-top:2px; }
  button[type="submit"] {
    display:block; width:100%; min-height:52px; margin-top:8px; border:0; border-radius:14px;
    background:var(--accent); color:#fff; font-weight:800; letter-spacing:.03em; font-size:1rem; cursor:pointer;
  }
  button[type="submit"]:hover { filter:brightness(1.05); }
  .err { background:#fef2f2; border:1px solid #fecaca; color:var(--err); padding:12px 14px; border-radius:12px; margin-bottom:12px; font-size:.92rem; }
  .ok { text-align:center; padding:28px 12px; }
  .ok h2 { margin:0 0 8px; color:var(--ok); }
  .ref {
    display:inline-block; margin:12px 0; padding:12px 14px; background:var(--soft);
    border:1px solid var(--line); border-radius:12px; font-family:Consolas,monospace; font-size:1.05rem; letter-spacing:.03em;
  }
  .ok a { color:var(--deep); font-weight:700; }
  @media (max-width:640px) {
    .wrap { padding:10px 10px 36px; }
    .grid { grid-template-columns:1fr; }
    .hero { border-radius:14px; padding:16px 14px; }
    .card { border-radius:14px; padding:14px; }
    .file-btn { max-width:none; }
  }
</style>
</head>
<body>
<div class="wrap">
  <header class="hero">
    <p class="eyebrow">Francophone Mobility Program (C16)</p>
    <h1><?= bbls_h($programTitle) ?></h1>
    <p>Complete your basic details and upload the required documents. All files must be clear and legible.</p>
  </header>

  <?php if ($doneRef !== ''): ?>
  <div class="card ok">
    <h2>Application received</h2>
    <p><?php if ($mailSent): ?>Your application and documents were emailed to our office.<?php else: ?>Your application is saved.<?php endif; ?>
      <?php if ($applicantMailSent): ?> A confirmation email was sent to <?= bbls_h($doneEmail) ?>.<?php elseif (!$notifyCandidateChosen): ?> Candidate email notification was not requested.<?php elseif ($doneEmail !== ''): ?> We could not send the confirmation email to <?= bbls_h($doneEmail) ?> — please keep your reference and contact the office if needed.<?php endif; ?></p>
    <div class="ref"><?= bbls_h($doneRef) ?></div>
    <p>Application ID: <?= bbls_h($doneUser) ?></p>
    <?php if ($isStaffAdd): ?>
    <p><a href="bbls-c16-applications.php">Back to BBLS applications</a></p>
    <?php else: ?>
    <p><a href="bbls-c16-application.php?new=1">Submit another application</a></p>
    <?php endif; ?>
  </div>
  <?php else: ?>

  <?php if ($error !== ''): ?><div class="err" role="alert"><?= bbls_h($error) ?> Please choose the documents again.</div><?php endif; ?>

  <form method="post" enctype="multipart/form-data" autocomplete="on" novalidate>
    <?php if ($isStaffAdd): ?><input type="hidden" name="staff_add" value="1"><?php endif; ?>

    <section class="card">
      <h2>Candidate details</h2>
      <div class="grid">
        <div class="field">
          <label for="title">Title</label>
          <select id="title" name="title">
            <option value="">Select</option>
            <?php foreach (['MR', 'MRS', 'MS', 'MISS', 'DR'] as $opt): ?>
            <option value="<?= $opt ?>"<?= $selected('title', $opt) ?>><?= $opt ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="gender">Gender *</label>
          <select id="gender" name="gender" required>
            <option value="">Select</option>
            <?php foreach (['Male', 'Female', 'Other'] as $opt): ?>
            <option value="<?= $opt ?>"<?= $selected('gender', $opt) ?>><?= $opt ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="first_name">First name *</label>
          <input id="first_name" type="text" name="first_name" required maxlength="120" autocomplete="given-name" value="<?= $v('first_name') ?>">
        </div>
        <div class="field">
          <label for="last_name">Last name *</label>
          <input id="last_name" type="text" name="last_name" required maxlength="120" autocomplete="family-name" value="<?= $v('last_name') ?>">
        </div>
        <div class="field">
          <label for="date_of_birth">Date of birth *</label>
          <input id="date_of_birth" type="date" name="date_of_birth" required value="<?= $v('date_of_birth') ?>">
        </div>
        <div class="field">
          <label for="nationality">Nationality *</label>
          <input id="nationality" type="text" name="nationality" required maxlength="80" value="<?= $v('nationality') ?>">
        </div>
        <div class="field">
          <label for="email">Email *</label>
          <input id="email" type="email" name="email" required maxlength="150" autocomplete="email" value="<?= $v('email') ?>">
        </div>
        <div class="field">
          <label for="phone">Phone *</label>
          <input id="phone" type="tel" name="phone" required maxlength="40" autocomplete="tel" value="<?= $v('phone') ?>">
        </div>
        <div class="field">
          <label for="whatsapp">WhatsApp</label>
          <input id="whatsapp" type="tel" name="whatsapp" maxlength="80" value="<?= $v('whatsapp') ?>">
        </div>
        <div class="field full">
          <label for="address">Address *</label>
          <textarea id="address" name="address" required maxlength="1000"><?= $v('address') ?></textarea>
        </div>
      </div>
    </section>

    <section class="card">
      <h2>French language proficiency</h2>
      <div class="radio-stack">
        <?php foreach ($proofTypes as $key => $label): ?>
        <label>
          <input type="radio" name="french_proof_type" value="<?= bbls_h($key) ?>" required<?= $checked('french_proof_type', $key) ?>>
          <span><?= bbls_h($label) ?></span>
        </label>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="card">
      <h2>Required application documents</h2>
      <div class="rules">
        <strong>Attachments</strong>
        <ol>
          <li>Updated Résumé/CV — preferably in Canadian format (PDF).</li>
          <li>Passport data page — clear, coloured copy of a valid passport (PDF).</li>
          <li>Recent passport-size photograph — clear photo with a white background (JPG or PNG).</li>
          <li>Proof of French language proficiency — TCF/TEF Canada (min. NCLC 5 speaking &amp; listening) or academic documents in French (PDF).</li>
        </ol>
        <p style="margin:8px 0 0">All documents must be clear and legible. Max 8 MB per file.</p>
      </div>
      <div class="docs" style="margin-top:12px">
        <div class="doc">
          <strong>1. Updated Résumé / CV *</strong>
          <div class="hint">PDF only · preferably Canadian format</div>
          <label class="file-btn">Choose CV PDF<input type="file" name="cv" accept=".pdf,application/pdf" required data-label="cv-name"></label>
          <span class="file-name" id="cv-name">No file selected</span>
        </div>
        <div class="doc">
          <strong>2. Passport data page *</strong>
          <div class="hint">PDF only · clear coloured copy</div>
          <label class="file-btn">Choose passport PDF<input type="file" name="passport" accept=".pdf,application/pdf" required data-label="passport-name"></label>
          <span class="file-name" id="passport-name">No file selected</span>
        </div>
        <div class="doc">
          <strong>3. Recent passport-size photograph *</strong>
          <div class="hint">JPG or PNG · white background</div>
          <label class="file-btn">Choose photo<input type="file" name="photo" accept=".jpg,.jpeg,.png,image/jpeg,image/png" required data-label="photo-name"></label>
          <span class="file-name" id="photo-name">No file selected</span>
        </div>
        <div class="doc">
          <strong>4. Proof of French language proficiency *</strong>
          <div class="hint">PDF only · TCF/TEF results or French academic documents</div>
          <label class="file-btn">Choose French proof PDF<input type="file" name="french" accept=".pdf,application/pdf" required data-label="french-name"></label>
          <span class="file-name" id="french-name">No file selected</span>
        </div>
      </div>
    </section>

    <section class="card">
      <label class="declare">
        <input type="checkbox" name="notify_candidate" value="1"<?= (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || (string) ($_POST['notify_candidate'] ?? '') === '1') ? ' checked' : '' ?>>
        <span>Notify the candidate by email after this application is submitted.</span>
      </label>
      <label class="declare">
        <input type="checkbox" name="declare" value="1" required<?= (string) ($_POST['declare'] ?? '') === '1' ? ' checked' : '' ?>>
        <span>I confirm that the information and documents provided are true, clear, and complete, and I authorize BBLS Immigration Law Firm Inc. / Parrot Canada Visa Consultant to process this Francophone Mobility (C16) application.</span>
      </label>
      <button type="submit">Submit application</button>
    </section>
  </form>
  <?php endif; ?>
</div>
<script>
(function () {
  document.querySelectorAll('input[type="file"][data-label]').forEach(function (input) {
    input.addEventListener('change', function () {
      var el = document.getElementById(input.getAttribute('data-label'));
      if (!el) return;
      var name = (input.files && input.files[0]) ? input.files[0].name : 'No file selected';
      el.textContent = name;
      el.classList.toggle('is-set', !!(input.files && input.files[0]));
    });
  });
})();
</script>
</body>
</html>
