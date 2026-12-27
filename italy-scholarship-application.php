<?php
declare(strict_types=1);

$staffMode = ($_GET['staff'] ?? null) === '1';
if (!$staffMode) {
    session_name('ITALY_SCHOLARSHIP_FORM');
}
session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/italy_scholarship.php';

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$staffId = $staffMode ? (int) italy_scholarship_staff($conn)['id'] : 0;
$formUrl = 'italy-scholarship-application.php' . ($staffMode ? '?staff=1' : '');
if (!$staffMode && !$isPost && isset($_GET['t'])) {
    $_SESSION['italy_scholarship_invite'] = italy_scholarship_text($_GET, 't');
    header('Location: ' . $formUrl, true, 303);
    exit;
}
$sessionKey = $staffMode ? 'italy_scholarship_staff_token' : 'italy_scholarship_invite';
if ($staffMode) {
    $_SESSION[$sessionKey] ??= bin2hex(random_bytes(32));
}
$token = $isPost && $_POST !== [] ? italy_scholarship_text($_POST, 'invite') : ($_SESSION[$sessionKey] ?? '');
if ($staffMode && !hash_equals($_SESSION[$sessionKey], $token)) {
    http_response_code(403);
    exit('Reopen the student form from the MIS and try again.');
}
$invite = italy_scholarship_invite($conn, $token);
$reference = $invite['reference_id'] ?? '';
$canSubmit = $staffMode || ($invite && $invite['active']);
if ($staffMode && !$isPost && $reference !== '' && ($_GET['new'] ?? null) === '1') {
    unset($_SESSION[$sessionKey]);
    header('Location: ' . $formUrl, true, 303);
    exit;
}
$error = '';
$values = [];
$declaration = italy_scholarship_text($_POST, 'declaration');
$_SESSION['italy_scholarship_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['italy_scholarship_csrf'];

if (!$canSubmit && $reference === '') {
    http_response_code(404);
} elseif ($isPost && $reference === '') {
    foreach (array_keys(ITALY_SCHOLARSHIP_FIELDS) as $key) {
        $values[$key] = italy_scholarship_text($_POST, $key);
    }
    foreach (['program_level', 'signature', 'signed_on'] as $key) {
        $values[$key] = italy_scholarship_text($_POST, $key);
    }
    try {
        if ($_POST === []) {
            throw new InvalidArgumentException('The submission could not be read. Choose smaller files and try again.');
        }
        if (!hash_equals($csrf, italy_scholarship_text($_POST, 'csrf'))) {
            throw new InvalidArgumentException('Your form session expired. Reopen your private link and try again.');
        }
        italy_scholarship_validate($values, $declaration);
        [$id] = italy_scholarship_submit($conn, $token, $values, $_FILES, $staffId);
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Italy Scholarship submission failed (' . $exception->getCode() . ')');
        $error = 'The application could not be saved. Please try again.';
    }
    if ($error === '') {
        $_SESSION[$sessionKey] = $token;
        session_write_close();
        header('Location: ' . $formUrl, true, 303);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            italy_scholarship_send_receipt($conn, $id);
        } catch (Throwable $exception) {
            error_log('Italy Scholarship receipt failed for application ' . $id . ' (' . $exception->getCode() . ')');
        }
        exit;
    }
}
session_write_close();

$h = 'edu_mandate_html';
$today = date('Y-m-d');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= ITALY_SCHOLARSHIP_TITLE ?></title>
<link rel="stylesheet" href="assets/italy-scholarship/form.css">
</head>
<body>
<main class="scholarship-paper">
    <header class="scholarship-header">
        <div class="scholarship-brand">
            <img src="assets/italy-scholarship/parrot-logo.png" alt="" width="76" height="76">
            <div><strong>PARROT CANADA VISA CONSULTANT CO. LTD.</strong><br>International Education Services</div>
        </div>
        <h1>ITALY SCHOLARSHIP APPLICATION FORM</h1>
        <p><strong>Academic Year 2027/2028</strong></p>
    </header>
    <?php if ($reference !== ''): ?>
    <section class="scholarship-message" role="status">
        <h2>Application received</h2>
        <p>Your reference number is <strong><?= $h($reference) ?></strong>. We’ll send confirmation to the email address you entered.</p>
        <?php if ($staffMode): ?><p><a href="<?= $h($formUrl . '&new=1') ?>">Start a new application</a></p><?php endif; ?>
    </section>
    <?php elseif (!$canSubmit): ?>
    <section class="scholarship-message">
        <h2>Private application</h2>
        <p>Ask Parrot Canada Visa Consultant for a valid one-time application link.</p>
    </section>
    <?php else: ?>
    <p>Complete this form and attach copies of the documents listed below.</p>
    <?php if ($error !== ''): ?><p class="scholarship-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
    <form method="post" action="<?= $h($formUrl) ?>" enctype="multipart/form-data">
        <input type="hidden" name="invite" value="<?= $h($token) ?>">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <section aria-labelledby="applicant-heading">
            <h2 id="applicant-heading">A. Applicant Information</h2>
            <div class="scholarship-grid">
            <?php foreach (ITALY_SCHOLARSHIP_FIELDS as $key => [$label, $type, $limit, $autocomplete]): ?>
                <label for="<?= $key ?>">
                    <?= $h($label) ?>
                    <input id="<?= $key ?>" name="<?= $key ?>" type="<?= $type ?>" maxlength="<?= $limit ?>"
                        autocomplete="<?= $autocomplete ?>" value="<?= $h($values[$key] ?? '') ?>"
                        <?= $type === 'date' ? 'min="1900-01-01" max="' . $today . '"' : '' ?> required>
                </label>
            <?php endforeach; ?>
            </div>
        </section>

        <fieldset>
            <legend>B. Program Level (select one)</legend>
            <?php foreach (ITALY_SCHOLARSHIP_LEVELS as $key => $label): ?>
            <label class="scholarship-choice">
                <input type="radio" name="program_level" value="<?= $key ?>" <?= ($values['program_level'] ?? '') === $key ? 'checked' : '' ?> required>
                <?= $h($label) ?>
            </label>
            <?php endforeach; ?>
        </fieldset>

        <section aria-labelledby="attachments-heading">
            <h2 id="attachments-heading">C. Required Attachments</h2>
            <p>PDF, JPG, or PNG. Up to 8 MB per file. Combine multiple transcript pages into one PDF.</p>
            <div class="scholarship-grid">
            <?php foreach (ITALY_SCHOLARSHIP_DOCUMENTS as $key => [$label, $level]): ?>
                <label for="<?= $key ?>" <?= $level !== null ? 'data-program="' . $level . '"' : '' ?>>
                    <?= $h($label) ?>
                    <input id="<?= $key ?>" name="<?= $key ?>" type="file" accept=".pdf,.jpg,.jpeg,.png"
                        <?= $level === null ? 'required' : '' ?>>
                </label>
            <?php endforeach; ?>
            </div>
        </section>

        <section aria-labelledby="declaration-heading">
            <h2 id="declaration-heading">D. Applicant Declaration</h2>
            <label class="scholarship-choice">
                <input type="checkbox" name="declaration" value="1" <?= $declaration === '1' ? 'checked' : '' ?> required>
                <?= $h(ITALY_SCHOLARSHIP_DECLARATION) ?>
            </label>
            <div class="scholarship-grid">
                <label for="signature">Signature
                    <input id="signature" name="signature" type="text" placeholder="Type your full name" maxlength="180"
                        value="<?= $h($values['signature'] ?? '') ?>" required>
                </label>
                <label for="signed_on">Date
                    <input id="signed_on" name="signed_on" type="date" value="<?= $h($values['signed_on'] ?? $today) ?>" max="<?= $today ?>" required>
                </label>
            </div>
        </section>
        <button type="submit">Submit application</button>
    </form>
    <?php endif; ?>
</main>
<script>
    const programOptions = document.querySelectorAll('input[name="program_level"]');
    const degreeDocuments = document.querySelectorAll('[data-program]');
    function updateDegreeDocuments() {
        const level = document.querySelector('input[name="program_level"]:checked')?.value;
        for (const row of degreeDocuments) {
            const active = row.dataset.program === level;
            row.hidden = !active;
            row.querySelector('input').disabled = !active;
            row.querySelector('input').required = active;
        }
    }
    programOptions.forEach(option => option.addEventListener('change', updateDegreeDocuments));
    updateDegreeDocuments();
</script>
</body>
</html>
