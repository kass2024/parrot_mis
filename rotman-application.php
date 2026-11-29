<?php
declare(strict_types=1);

session_name('ROTMAN_APPLICATION');
session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/helpers/rotman_form.php';

$_SESSION['rotman_form_token'] ??= bin2hex(random_bytes(32));
$errors = [];
$values = [];
$emailNotice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = $_POST['fields'] ?? null;
    $token = $_POST['token'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['rotman_form_token'], $token) || !is_array($submitted)) {
        http_response_code(400);
        $errors[] = 'Reload the form and try again.';
    } else {
        $values = rotman_collect_fields($submitted, $errors);
        if ($errors === []) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            try {
                require __DIR__ . '/db.php';
                $reference = 'RASS-' . strtoupper(bin2hex(random_bytes(7)));
                $payload = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $stmt = $conn->prepare(
                    'INSERT INTO rotman_applications (reference_id, given_name, surname, email, form_data) VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->bind_param(
                    'sssss',
                    $reference,
                    $values['given_name'],
                    $values['surname'],
                    $values['email'],
                    $payload
                );
                $stmt->execute();
                $stmt->close();

                $fullName = trim($values['given_name'] . ' ' . $values['surname']);
                try {
                    rotman_send_submission_receipt($values['email'], $fullName, $reference);
                } catch (Throwable $mailError) {
                    error_log('Rotman submission receipt failed (' . $mailError->getCode() . ')');
                }

                $_SESSION['rotman_receipt'] = $reference;
                $_SESSION['rotman_receipt_email'] = $values['email'];
                $_SESSION['rotman_form_token'] = bin2hex(random_bytes(32));
                header('Location: rotman-application.php?submitted=1', true, 303);
                exit;
            } catch (Throwable $error) {
                error_log('Rotman application submission failed (' . $error->getCode() . ')');
                $errors[] = 'The application could not be saved. Please try again.';
                http_response_code(503);
            }
        } else {
            http_response_code(422);
        }
    }
}
$receipt = isset($_GET['submitted']) && $_SERVER['REQUEST_METHOD'] === 'GET' ? (string) ($_SESSION['rotman_receipt'] ?? '') : '';
$receiptEmail = $receipt !== '' ? (string) ($_SESSION['rotman_receipt_email'] ?? '') : '';
$fieldMap = rotman_html_field_map();
$choiceMap = rotman_html_choice_map();
$required = array_fill_keys(rotman_required_fields(), true);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rotman International Student Application</title>
<link rel="stylesheet" href="assets/rotman/form.css">
</head>
<body>
<main>
<div class="form-sheet">
<?php if ($receipt !== ''): ?>
    <div class="form-hero">
        <div class="form-hero-brand">
            <h1>Application submitted</h1>
            <p>Your Rotman application is pending review.</p>
        </div>
    </div>
    <div class="form-success" role="status">
        <p>Reference number: <strong><?= rotman_html($receipt) ?></strong></p>
        <?php if ($receiptEmail !== ''): ?>
        <p>A confirmation was sent to <strong><?= rotman_html($receiptEmail) ?></strong>.</p>
        <?php endif; ?>
        <p>Save your reference number for follow-up.</p>
    </div>
    <p><a href="rotman-application.php">Start another application</a></p>
<?php else: ?>
    <div class="form-hero">
        <div class="form-hero-brand">
            <h1>Rotman Arts &amp; Science School</h1>
            <p>International Student Application Form<br>130 Racco Parkway, Thornhill, Ontario, L4J 8X9</p>
        </div>
        <div class="office-box" aria-hidden="true">
            <strong>For office use only</strong>
            <span>File no.</span>
            <span>Grade</span>
            <span>Date</span>
        </div>
    </div>
    <p class="form-note">Complete the form in English. The student’s surname, given name and email are required. After you submit, a confirmation is emailed to the student address you provide.</p>
    <?php if ($errors): ?>
    <div class="form-errors" role="alert">
        <p>Check the form before submitting.</p>
        <ul><?php foreach (array_unique($errors) as $error): ?><li><?= rotman_html($error) ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <form method="post" action="rotman-application.php" novalidate>
        <input type="hidden" name="token" value="<?= rotman_html($_SESSION['rotman_form_token']) ?>">
        <?php foreach (rotman_html_sections() as $section): ?>
        <section class="section">
            <h2><?= rotman_html($section['title']) ?></h2>
            <?php if (!empty($section['hint'])): ?>
            <p class="hint"><?= rotman_html((string) $section['hint']) ?></p>
            <?php endif; ?>

            <?php if ($section['choices'] !== []): ?>
            <div class="field full" style="margin-bottom:8px">
                <?php foreach ($section['choices'] as $choiceName):
                    if (!isset($choiceMap[$choiceName])) {
                        continue;
                    }
                    $options = $choiceMap[$choiceName];
                    $isSingle = count($options) === 1;
                ?>
                <div class="choices" role="group" aria-label="<?= rotman_html($choiceName) ?>">
                    <?php foreach ($options as $optValue => $optLabel): ?>
                    <label class="choice">
                        <input
                            type="<?= $isSingle ? 'checkbox' : 'radio' ?>"
                            name="fields[<?= rotman_html($choiceName) ?>]"
                            value="<?= rotman_html($optValue) ?>"
                            <?= ($values[$choiceName] ?? '') === $optValue ? 'checked' : '' ?>
                        >
                        <span><?= rotman_html($optLabel) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($section['fields'] !== []): ?>
            <div class="grid">
                <?php foreach ($section['fields'] as $fieldName):
                    if (!isset($fieldMap[$fieldName])) {
                        continue;
                    }
                    [$label, $type] = $fieldMap[$fieldName];
                    $isLong = in_array($fieldName, ['home_street', 'host_street', 'custodian_street', 'medical_details', 'learning_details', 'agency_street'], true);
                ?>
                <div class="field<?= $isLong ? ' full' : '' ?>">
                    <label for="f_<?= rotman_html($fieldName) ?>"><?= rotman_html($label) ?><?= isset($required[$fieldName]) ? ' *' : '' ?></label>
                    <?php if (in_array($fieldName, ['medical_details', 'learning_details'], true)): ?>
                    <textarea id="f_<?= rotman_html($fieldName) ?>" name="fields[<?= rotman_html($fieldName) ?>]" rows="3" maxlength="<?= rotman_field_limit('text') ?>"><?= rotman_html($values[$fieldName] ?? '') ?></textarea>
                    <?php else: ?>
                    <input
                        id="f_<?= rotman_html($fieldName) ?>"
                        type="<?= rotman_html($type) ?>"
                        name="fields[<?= rotman_html($fieldName) ?>]"
                        value="<?= rotman_html($values[$fieldName] ?? '') ?>"
                        maxlength="<?= rotman_field_limit($type) ?>"
                        <?= isset($required[$fieldName]) ? 'required' : '' ?>
                        autocomplete="off"
                    >
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
        <div class="actions">
            <button type="submit">Submit application</button>
        </div>
    </form>
<?php endif; ?>
</div>
</main>
</body>
</html>
