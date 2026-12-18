<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers/edu_mandate_review.php';
require_once __DIR__ . '/helpers/edu_mandate_uploads.php';
session_name('EDU_MANDATE_FORM');
session_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['programs'])) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $institutionId = filter_var($_GET['programs'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    echo json_encode($institutionId ? edu_mandate_programs($conn, $institutionId) : [], JSON_THROW_ON_ERROR);
    exit;
}

header('Cache-Control: private, no-store');
$_SESSION['edu_mandate_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['edu_mandate_token'];
$batch = bin2hex(random_bytes(16));
$uploadIds = [];
$staged = [];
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
        $postedIds = $_POST['upload_ids'] ?? [];
        $postedBatch = $_POST['upload_batch'] ?? null;
        if (!is_array($postedIds) || count($postedIds) > EDU_MANDATE_UPLOAD_LIMIT
            || count(array_filter($postedIds, 'edu_mandate_upload_key')) !== count($postedIds)
            || ($postedIds !== [] && !edu_mandate_upload_key($postedBatch))) {
            throw new InvalidArgumentException('Reload the form and reattach your documents.');
        }
        if (edu_mandate_upload_key($postedBatch)) {
            $batch = $postedBatch;
        }
        $uploadIds = array_values(array_unique($postedIds));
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
        $owner = edu_mandate_upload_owner($token, $batch);
        $conn->begin_transaction();
        $transactionOpen = true;
        $staged = edu_mandate_pending_uploads($conn, $owner, $uploadIds, true);
        if (count($staged) !== count($uploadIds)) {
            throw new InvalidArgumentException('One of the uploads has expired or was removed. Reattach it before submitting.');
        }
        foreach ($staged as $uploaded) {
            if (edu_mandate_document_path($uploaded['filename']) === null) {
                throw new InvalidArgumentException('An uploaded file is unavailable. Remove it and reattach the file.');
            }
        }
        $stagedKinds = array_column($staged, 'kind');
        foreach (EDU_MANDATE_DOCUMENTS as $field => [$label, $required]) {
            $uploaded = in_array($field, $stagedKinds, true);
            foreach (edu_mandate_uploads($field) as $file) {
                $name = edu_mandate_store_document($field, $file);
                if ($name !== '') {
                    $documents[] = [$field, $name];
                    $uploaded = true;
                }
            }
            if ($required && !$uploaded) {
                throw new InvalidArgumentException('The ' . $label . ' upload is required.');
            }
        }
        $reference = 'EDU-' . strtoupper(bin2hex(random_bytes(6)));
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
        if ($documents !== [] || $staged !== []) {
            $stmt = $conn->prepare('INSERT INTO edu_mandate_documents (application_id, kind, filename) VALUES (?, ?, ?)');
            foreach ($documents as [$kind, $name]) {
                $stmt->execute([$applicationId, $kind, $name]);
            }
            $delete = $conn->prepare('DELETE FROM edu_mandate_pending_uploads WHERE owner = ? AND id = ?');
            foreach ($staged as $uploaded) {
                $stmt->execute([$applicationId, $uploaded['kind'], $uploaded['filename']]);
                $delete->execute([$owner, $uploaded['id']]);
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
        if ($uploadIds !== []) {
            $staged = edu_mandate_pending_uploads($conn, edu_mandate_upload_owner($token, $batch), $uploadIds);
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
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
<link rel="stylesheet" href="assets/edu-mandate/form.css?v=5">
</head>
<body>
<main class="mandate-shell mandate-public">
    <header class="mandate-header">
        <h1><?= edu_mandate_html(EDU_MANDATE_TITLE) ?></h1>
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
            <input type="hidden" name="upload_batch" value="<?= edu_mandate_html($batch) ?>">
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
                <div class="fields study-fields">
                    <div>
                        <label for="country">Study destination</label>
                        <select id="country" name="country" required>
                            <option value="">Choose a country</option>
                            <?php foreach ($countries as $country): ?>
                                <option value="<?= edu_mandate_html($country) ?>" <?= ($values['country'] ?? '') === $country ? 'selected' : '' ?>><?= edu_mandate_html($country) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="institution">University or institution</label>
                        <select id="institution" name="institution" required disabled><option value="">Choose an institution</option></select>
                    </div>
                    <div class="wide">
                        <label for="program">Program</label>
                        <select id="program" name="program" required disabled><option value="">Choose a program</option></select>
                    </div>
                    <label class="wide" id="specialization-label" for="specialization" hidden>Specialization <span class="optional">Optional</span>
                        <select id="specialization" name="specialization" disabled><option value="">Choose a specialization</option></select>
                    </label>
                </div>
                <p id="catalog-status" class="hint" role="status"></p>
                <noscript><p class="error">Enable JavaScript to select a program and submit this form.</p></noscript>
            </section>
            <section class="panel" aria-labelledby="documents-title">
                <h2 id="documents-title">Supporting documents</h2>
                <p class="hint">PDF, JPG, PNG, DOC, or DOCX. Up to 8 MB per file.</p>
                <div class="document-list">
                    <?php foreach (EDU_MANDATE_DOCUMENTS as $field => [$label, $required]): ?>
                        <div class="document-row">
                            <label for="<?= $field ?>"><?= edu_mandate_html($label) ?>
                                <span class="<?= $required ? 'required-label' : 'optional' ?>"><?= $required ? 'Required' : 'Optional' ?></span>
                            </label>
                            <div class="document-control">
                                <input type="file" id="<?= $field ?>" name="<?= $field ?><?= $field === 'academic_file' ? '[]' : '' ?>"
                                    aria-describedby="<?= $field ?>-uploads" data-document-kind="<?= $field ?>"
                                    <?= $field === 'academic_file' ? 'multiple' : '' ?> <?= $required ? 'required' : '' ?>
                                    accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
                                <ul id="<?= $field ?>-uploads" class="uploaded-files" aria-live="polite"></ul>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <div class="submit-panel">
                <p>We’ll send a confirmation to your student email address.</p>
                <button type="submit" id="submit-mandate" class="button" disabled>Submit application</button>
            </div>
        </form>
    </div>
    <script type="application/json" id="mandate-catalog"><?= json_encode([
        'institutions' => $institutions,
        'institution' => $values['institution'] ?? '',
        'program' => $values['program'] ?? '',
        'specialization' => $values['specialization'] ?? '',
    ], $jsonFlags) ?></script>
    <script type="application/json" id="mandate-uploads"><?= json_encode(array_map(
        static fn(array $file): array => ['id' => $file['id'], 'kind' => $file['kind'], 'name' => $file['display_name']],
        $staged
    ), $jsonFlags) ?></script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js" defer></script>
    <script src="assets/edu-mandate/form.js?v=5" defer></script>
    <script src="assets/edu-mandate/upload.js?v=1" defer></script>
    <?php endif; ?>
</main>
</body>
</html>
