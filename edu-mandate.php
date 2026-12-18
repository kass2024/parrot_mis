<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers/edu_mandate_review.php';
session_name('EDU_MANDATE_FORM');
session_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && (isset($_GET['programs']) || isset($_GET['search']))) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    if (isset($_GET['search'])) {
        $search = is_string($_GET['search']) ? mb_substr(trim($_GET['search']), 0, 120) : '';
        $country = is_string($_GET['country'] ?? null) ? mb_substr($_GET['country'], 0, 100) : '';
        $institutionId = filter_var($_GET['institution'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $result = mb_strlen($search) >= 2 ? edu_mandate_search_programs($conn, $search, $country, $institutionId) : [];
    } else {
        $institutionId = filter_var($_GET['programs'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $result = $institutionId ? edu_mandate_programs($conn, $institutionId) : [];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}

header('Cache-Control: private, no-store');
$_SESSION['edu_mandate_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['edu_mandate_token'];
$values = [];
$error = '';
$fields = [
    'full_name' => ['Full name', 'text', 180, 'name', true],
    'email' => ['Email', 'email', 254, 'email', true],
    'phone' => ['Phone or WhatsApp', 'tel', 50, 'tel', true],
    'residence' => ['Country of residence', 'text', 100, 'country-name', false],
    'highest_qualification' => ['Highest qualification', 'text', 180, 'off', false],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $documents = [];
    $transactionOpen = false;
    $applicationId = 0;
    try {
        $postedToken = $_POST['token'] ?? null;
        if (!is_string($postedToken) || !hash_equals($token, $postedToken)) {
            throw new InvalidArgumentException('Reload the form and try again. Attachments must be 8 MB or less each.');
        }
        foreach (array_merge(array_keys($fields), ['country', 'institution', 'program', 'specialization']) as $name) {
            $value = $_POST[$name] ?? '';
            $values[$name] = is_string($value) ? trim($value) : '';
        }
        foreach ($fields as $name => [$label, , $limit, , $required]) {
            $value = $values[$name];
            if (($required && $value === '') || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit) {
                throw new InvalidArgumentException('Enter a valid value for ' . $label . '.');
            }
        }
        if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        $officeEmails = array_merge(edu_mandate_approval_defaults($conn), [EDU_MANDATE_APPROVAL_EMAIL, EDU_MANDATE_APPROVAL_CC]);
        if (in_array(strtolower($values['email']), $officeEmails, true)) {
            throw new InvalidArgumentException('Enter the student’s own email address.');
        }
        $programId = filter_var($values['program'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $institutionId = filter_var($values['institution'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $program = $programId && $institutionId && mb_strlen($values['country'], 'UTF-8') <= 100
            ? edu_mandate_selected_program($conn, $programId, $institutionId, $values['country']) : null;
        if ($program === null) {
            throw new InvalidArgumentException('Choose a country, institution, and program from the list.');
        }
        $specialization = $values['specialization'];
        if ($specialization !== '' && !in_array($specialization, edu_mandate_specializations($program['specializations']), true)) {
            throw new InvalidArgumentException('Choose a specialization listed for your program.');
        }
        foreach (array_keys(EDU_MANDATE_DOCUMENTS) as $field) {
            foreach (edu_mandate_uploads($field) as $file) {
                $name = edu_mandate_store_document($field, $file);
                if ($name !== '') {
                    $documents[] = [$field, $name];
                }
            }
        }
        $reference = 'EDU-' . strtoupper(bin2hex(random_bytes(6)));
        $conn->begin_transaction();
        $transactionOpen = true;
        $stmt = $conn->prepare(
            'INSERT INTO edu_mandate_applications
                (reference_id, full_name, email, phone, residence, highest_qualification, program_id, specialization, receipt_queued_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([
            $reference, $values['full_name'], $values['email'], $values['phone'], $values['residence'],
            $values['highest_qualification'], $programId, $specialization,
        ]);
        $applicationId = (int) $conn->insert_id;
        if ($documents !== []) {
            $stmt = $conn->prepare('INSERT INTO edu_mandate_documents (application_id, kind, filename) VALUES (?, ?, ?)');
            foreach ($documents as [$kind, $name]) {
                $stmt->execute([$applicationId, $kind, $name]);
            }
        }
        $conn->commit();
        $transactionOpen = false;
        $_SESSION['edu_mandate_receipt'] = $reference;
        $_SESSION['edu_mandate_token'] = bin2hex(random_bytes(32));
    } catch (Throwable $failure) {
        if ($transactionOpen) {
            $conn->rollback();
        }
        $applicationId = 0;
        foreach ($documents as [, $filename]) {
            unlink(edu_mandate_storage_dir() . '/' . $filename);
        }
        if ($failure instanceof InvalidArgumentException) {
            http_response_code(422);
            $error = $failure->getMessage();
        } else {
            http_response_code(503);
            error_log('EDU Mandate submission failed (' . $failure->getCode() . ')');
            $error = 'The application could not be saved. Please try again.';
        }
    }
    if ($applicationId > 0) {
        session_write_close();
        try {
            edu_mandate_send_receipt($conn, $applicationId);
        } catch (Throwable $failure) {
            error_log('EDU Mandate receipt deferred for application ' . $applicationId . ' (' . $failure->getCode() . ')');
        }
        header('Location: edu-mandate.php?submitted=1', true, 303);
        exit;
    }
}

$receipt = isset($_GET['submitted']) ? ($_SESSION['edu_mandate_receipt'] ?? '') : '';
$institutions = edu_mandate_institutions($conn);
$countries = array_unique(array_column($institutions, 'country'));
$jsonFlags = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= edu_mandate_html(EDU_MANDATE_TITLE) ?></title>
<link rel="stylesheet" href="assets/edu-mandate/form.css">
</head>
<body>
<main class="mandate-shell">
    <header class="mandate-header">
        <div class="brand"><img src="assets/brand/parrot-canada-logo.png" alt="" width="44" height="44"><span>Parrot Canada Visa Consultant Co. Ltd</span></div>
        <h1>EDU Mandate</h1>
        <p>International study application</p>
    </header>
    <?php if ($receipt !== ''): ?>
        <section class="receipt panel">
            <h2>Application received</h2>
            <p>Keep your reference number <strong><?= edu_mandate_html($receipt) ?></strong>. Your confirmation is sent to the student email address you entered.</p>
            <a class="button secondary" href="edu-mandate.php">Start another application</a>
        </section>
    <?php else: ?>
    <div class="mandate-layout">
        <form id="mandate-form" method="post" action="edu-mandate.php" enctype="multipart/form-data">
            <input type="hidden" name="token" value="<?= edu_mandate_html($token) ?>">
            <?php if ($error !== ''): ?><p class="error" role="alert"><?= edu_mandate_html($error) ?></p><?php endif; ?>
            <section class="panel" aria-labelledby="student-title">
                <h2 id="student-title">Student information</h2>
                <div class="fields">
                    <?php foreach ($fields as $name => [$label, $type, $limit, $autocomplete, $required]): ?>
                    <label for="<?= $name ?>"><?= edu_mandate_html($label) ?><?= $required ? '' : ' <span class="optional">Optional</span>' ?>
                        <input id="<?= $name ?>" type="<?= $type ?>" name="<?= $name ?>" autocomplete="<?= $autocomplete ?>" maxlength="<?= $limit ?>"
                            value="<?= edu_mandate_html($values[$name] ?? '') ?>" <?= $required ? 'required' : '' ?>>
                    </label>
                    <?php endforeach; ?>
                </div>
            </section>
            <section class="panel" aria-labelledby="study-title">
                <h2 id="study-title">Study choice</h2>
                <div class="catalog-search">
                    <label for="program-search">Search the program catalog</label>
                    <input type="search" id="program-search" maxlength="120" placeholder="Try Early Childhood Education Vanier" autocomplete="off"
                        aria-controls="program-results" aria-describedby="search-hint">
                    <p class="hint" id="search-hint">Search by program, institution, country, campus, or specialization.</p>
                    <p id="search-status" class="hint" role="status"></p>
                    <ul id="program-results" class="program-results" hidden></ul>
                </div>
                <div class="fields study-fields">
                    <label for="country">Study destination
                        <select id="country" name="country" required>
                            <option value="">Choose a country</option>
                            <?php foreach ($countries as $country): ?>
                                <option value="<?= edu_mandate_html($country) ?>" <?= ($values['country'] ?? '') === $country ? 'selected' : '' ?>><?= edu_mandate_html($country) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label for="institution">University or institution
                        <select id="institution" name="institution" required disabled><option value="">Choose an institution</option></select>
                    </label>
                    <label class="wide" for="program">Program
                        <select id="program" name="program" required disabled><option value="">Choose a program</option></select>
                    </label>
                    <label class="wide" id="specialization-label" for="specialization" hidden>Specialization <span class="optional">Optional</span>
                        <select id="specialization" name="specialization" disabled><option value="">Choose a specialization</option></select>
                    </label>
                </div>
                <p id="catalog-status" class="hint" role="status"></p>
                <noscript><p class="error">Enable JavaScript to select a program and submit this form.</p></noscript>
            </section>
            <section class="panel" aria-labelledby="documents-title">
                <h2 id="documents-title">Supporting documents</h2>
                <p class="hint">Optional. PDF, JPG, PNG, DOC, or DOCX. Up to 8 MB per file.</p>
                <div class="document-list">
                    <?php foreach (EDU_MANDATE_DOCUMENTS as $field => [$label, $description]): ?>
                        <div class="document-row">
                            <div>
                                <label for="<?= $field ?>"><?= edu_mandate_html($label) ?></label>
                                <p class="hint" id="<?= $field ?>-hint"><?= edu_mandate_html($description) ?></p>
                            </div>
                            <input type="file" id="<?= $field ?>" name="<?= $field ?><?= $field === 'academic_file' ? '[]' : '' ?>"
                                aria-describedby="<?= $field ?>-hint" <?= $field === 'academic_file' ? 'multiple' : '' ?>
                                accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <div class="submit-panel">
                <p>We’ll send a confirmation to your student email address.</p>
                <button type="submit" id="submit-mandate" class="button" disabled>Submit application</button>
            </div>
        </form>
        <aside class="selection panel" aria-labelledby="selection-title">
            <h2 id="selection-title">Your selection</h2>
            <p id="selection-empty" class="hint">Choose a program to review your study choice.</p>
            <dl id="selection-details" hidden>
                <dt>Program</dt><dd id="summary-program"></dd>
                <dt>Institution</dt><dd id="summary-institution"></dd>
                <dt>Destination</dt><dd id="summary-country"></dd>
                <div id="summary-specialization-row" hidden><dt>Specialization</dt><dd id="summary-specialization"></dd></div>
            </dl>
        </aside>
    </div>
    <script type="application/json" id="mandate-catalog"><?= json_encode([
        'institutions' => $institutions,
        'institution' => $values['institution'] ?? '',
        'program' => $values['program'] ?? '',
        'specialization' => $values['specialization'] ?? '',
    ], $jsonFlags) ?></script>
    <script src="assets/edu-mandate/form.js" defer></script>
    <?php endif; ?>
</main>
</body>
</html>
