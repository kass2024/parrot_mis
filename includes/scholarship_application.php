<?php
declare(strict_types=1);

if (!defined('PCVC_SCHOLARSHIP_COUNTRY')) {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/helpers/scholarship.php';

$program = scholarship_program(PCVC_SCHOLARSHIP_COUNTRY);
$publicItaly = $program['country'] === 'italy';
$applicationPath = $program['route'] . '-application.php';
$staffMode = ($_GET['staff'] ?? null) === '1';
$sharedMode = !$staffMode && (isset($_GET['share']) || ($_GET['shared'] ?? null) === '1');
if (!$staffMode) {
    session_name(strtoupper($program['tables']) . '_FORM');
}
session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

require_once dirname(__DIR__) . '/db.php';

$prefix = $program['tables'];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($publicItaly && $staffMode && empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    session_write_close();
    header('Location: ' . $applicationPath, true, 303);
    exit;
}
$privateMode = isset($_GET['t']) || ($_GET['private'] ?? null) === '1'
    || ($isPost && isset($_SESSION[$prefix . '_invite'])
        && hash_equals($_SESSION[$prefix . '_invite'], scholarship_text($_POST, 'invite')));
$publicMode = $publicItaly && !$staffMode && !$sharedMode && !$privateMode;
$staffId = $staffMode ? (int) scholarship_staff($conn)['id'] : 0;
$formUrl = $applicationPath . match (true) {
    $staffMode => '?staff=1',
    $sharedMode => '?shared=1',
    $publicItaly && $privateMode => '?private=1',
    default => '',
};
$sharedAccessKey = $prefix . '_shared_access';
$sharedToken = $sharedMode ? scholarship_shared_token($program, $conn) : '';
if (!$isPost && $sharedMode && isset($_GET['share'])) {
    $entered = scholarship_text($_GET, 'share');
    if ($sharedToken !== '' && hash_equals($sharedToken, $entered)) {
        $_SESSION[$sharedAccessKey] = $sharedToken;
    } else {
        unset($_SESSION[$sharedAccessKey]);
    }
    header('Location: ' . $formUrl, true, 303);
    exit;
}
$sharedAccess = $sharedMode && $sharedToken !== '' && hash_equals($sharedToken, $_SESSION[$sharedAccessKey] ?? '');
$sessionKey = $prefix . match (true) {
    $staffMode => '_staff_token',
    $sharedMode => '_shared_submission',
    $publicMode => '_public_submission',
    default => '_invite',
};
if (!$staffMode && !$sharedMode && !$isPost && isset($_GET['t'])) {
    $_SESSION[$sessionKey] = scholarship_text($_GET, 't');
    header('Location: ' . $formUrl, true, 303);
    exit;
}

$directEntry = $staffMode || $sharedAccess || $publicMode;
if ($directEntry) {
    $_SESSION[$sessionKey] ??= bin2hex(random_bytes(32));
}
$token = $isPost && $_POST !== [] ? scholarship_text($_POST, 'invite') : ($_SESSION[$sessionKey] ?? '');
if ($directEntry && !hash_equals($_SESSION[$sessionKey], $token)) {
    http_response_code(403);
    exit('Reopen the student form and try again.');
}
$invite = $sharedMode && !$sharedAccess ? null : scholarship_invite($program, $conn, $token);
$reference = $invite['reference_id'] ?? '';
$canSubmit = $directEntry || ($invite && $invite['active']);
if ($directEntry && !$isPost && $reference !== '' && ($_GET['new'] ?? null) === '1') {
    unset($_SESSION[$sessionKey]);
    header('Location: ' . $formUrl, true, 303);
    exit;
}

$error = '';
$values = [];
$declaration = scholarship_text($_POST, 'declaration');
$csrfKey = $prefix . '_csrf';
$_SESSION[$csrfKey] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION[$csrfKey];
$uploadLimit = max(0, ini_parse_quantity((string) ini_get('post_max_size')) - 65536);
if (!$canSubmit && $reference === '') {
    http_response_code(404);
} elseif ($isPost && $reference === '') {
    foreach ([...array_keys($program['fields']), 'program_level', 'signature', 'signed_on'] as $key) {
        $values[$key] = scholarship_text($_POST, $key);
    }
    try {
        if ($_POST === []) {
            throw new InvalidArgumentException('The submission could not be read. Choose smaller files and try again.');
        }
        if (!hash_equals($csrf, scholarship_text($_POST, 'csrf'))) {
            throw new InvalidArgumentException('Your form session expired. Reopen your application link and try again.');
        }
        scholarship_validate($program, $values, $declaration);
        [$id] = scholarship_submit($program, $conn, $token, $values, $_FILES, $staffId, $sharedAccess, $publicMode);
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log($program['name'] . ' submission failed (' . $exception->getCode() . ')');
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
            scholarship_send_receipt($program, $conn, $id);
        } catch (Throwable $exception) {
            error_log($program['name'] . ' receipt failed for application ' . $id . ' (' . $exception->getCode() . ')');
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
<title><?= $h($program['title']) ?></title>
<link rel="stylesheet" href="assets/italy-scholarship/form.css">
</head>
<body>
<main class="scholarship-paper">
    <header class="scholarship-header">
        <div class="scholarship-brand">
            <img src="assets/italy-scholarship/parrot-logo.png" alt="" width="76" height="76">
            <div><strong>PARROT CANADA VISA CONSULTANT CO. LTD.</strong><br>International Education Services</div>
        </div>
        <h1><?= $h($program['heading']) ?></h1>
        <p><strong><?= $h($program['year']) ?></strong></p>
    </header>
    <?php if ($reference !== ''): ?>
    <section class="scholarship-message" role="status">
        <h2>Application received</h2>
        <p>Your reference number is <strong><?= $h($reference) ?></strong>. We’ll send confirmation to the email address you entered.</p>
        <?php if ($directEntry): ?><p><a href="<?= $h($formUrl . (str_contains($formUrl, '?') ? '&' : '?') . 'new=1') ?>">Start a new application</a></p><?php endif; ?>
    </section>
    <?php elseif (!$canSubmit): ?>
    <section class="scholarship-message">
        <h2>Private application</h2>
        <p>Ask Parrot Canada Visa Consultant for a valid application link.</p>
    </section>
    <?php else: ?>
    <p><?= $h($program['instructions']) ?></p>
    <?php if ($error !== ''): ?><p class="scholarship-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
    <form method="post" action="<?= $h($formUrl) ?>" enctype="multipart/form-data">
        <input type="hidden" name="invite" value="<?= $h($token) ?>">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <section aria-labelledby="applicant-heading">
            <h2 id="applicant-heading">A. Applicant Information</h2>
            <div class="scholarship-grid">
            <?php foreach ($program['fields'] as $key => [$label, $type, $limit, $autocomplete]): ?>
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
            <?php foreach ($program['levels'] as $key => $label): ?>
            <label class="scholarship-choice">
                <input type="radio" name="program_level" value="<?= $key ?>" <?= ($values['program_level'] ?? '') === $key ? 'checked' : '' ?> required>
                <?= $h($label) ?>
            </label>
            <?php endforeach; ?>
        </fieldset>

        <section aria-labelledby="attachments-heading">
            <h2 id="attachments-heading">C. Required Attachments</h2>
            <p>PDF, JPG, or PNG. Up to 8 MB per file. Combine multiple pages of one document into one PDF.
            <?php if ($uploadLimit > 0): ?> Total upload limit <?= (int) floor($uploadLimit / 1048576) ?> MB.<?php endif; ?></p>
            <div class="scholarship-grid">
            <?php foreach ($program['documents'] as $key => [$label, $levels, $required]): ?>
                <label for="<?= $key ?>" <?= $levels !== [] ? 'data-programs="' . $h(implode(' ', $levels)) . '"' : '' ?>>
                    <?= $h($label) ?><?= !$required ? ' <span class="document-optional">Optional</span>' : '' ?>
                    <input id="<?= $key ?>" name="<?= $key ?>" type="file" accept=".pdf,.jpg,.jpeg,.png"
                        <?= $required ? 'data-required="1"' : '' ?> <?= $required && $levels === [] ? 'required' : '' ?>>
                </label>
            <?php endforeach; ?>
            </div>
        </section>

        <section aria-labelledby="declaration-heading">
            <h2 id="declaration-heading">D. Applicant Declaration</h2>
            <label class="scholarship-choice">
                <input type="checkbox" name="declaration" value="1" <?= $declaration === '1' ? 'checked' : '' ?> required>
                <span><?= implode('<br>', array_map($h, $program['declaration'])) ?></span>
            </label>
            <div class="scholarship-grid">
                <?php if ($program['country'] === 'china'): ?>
                <label for="declaration_name">Applicant?s Full Name
                    <input id="declaration_name" type="text" value="<?= $h($values['full_name'] ?? '') ?>" readonly>
                </label>
                <?php endif; ?>
                <label for="signature">Signature
                    <input id="signature" name="signature" type="text" placeholder="Type your full name" maxlength="180"
                        value="<?= $h($values['signature'] ?? '') ?>" required>
                </label>
                <label for="signed_on">Date
                    <input id="signed_on" name="signed_on" type="date" value="<?= $h($values['signed_on'] ?? $today) ?>" max="<?= $today ?>" required>
                </label>
            </div>
        </section>
        <p class="scholarship-error" id="file-size-error" role="alert" hidden></p>
        <button type="submit">Submit application</button>
    </form>
    <?php endif; ?>
</main>
<script>
    const programOptions = document.querySelectorAll('input[name="program_level"]');
    const degreeDocuments = document.querySelectorAll('[data-programs]');
    function updateDegreeDocuments() {
        const level = document.querySelector('input[name="program_level"]:checked')?.value;
        for (const row of degreeDocuments) {
            const active = row.dataset.programs.split(' ').includes(level);
            row.hidden = !active;
            row.querySelector('input').disabled = !active;
            row.querySelector('input').required = active && row.querySelector('input').dataset.required === '1';
        }
    }
    programOptions.forEach(option => option.addEventListener('change', updateDegreeDocuments));
    updateDegreeDocuments();
    const applicantName = document.getElementById('full_name');
    const declarationName = document.getElementById('declaration_name');
    applicantName?.addEventListener('input', () => {
        if (declarationName) declarationName.value = applicantName.value;
    });
    document.querySelector('form')?.addEventListener('submit', event => {
        const limit = <?= (int) $uploadLimit ?>;
        const fields = [...event.target.querySelectorAll('input[type="file"]:not(:disabled)')];
        const files = fields.flatMap(input => [...input.files]);
        const oversized = files.some(file => file.size > 8 * 1024 * 1024);
        const notice = document.getElementById('file-size-error');
        const total = files.reduce((size, file) => size + file.size, 0);
        const message = oversized ? 'Each supporting document must be 8 MB or less.'
            : limit > 0 && total > limit ? 'Compress the supporting documents to fit the total upload limit.' : '';
        notice.textContent = message;
        notice.hidden = !message;
        if (message) event.preventDefault();
    });
</script>
</body>
</html>
