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
$required = array_fill_keys(rotman_required_fields(), true);
$fieldH = rotman_pct_field_h();
$checkSize = rotman_pct_check();
$cssVer = (string) (@filemtime(__DIR__ . '/assets/rotman/form.css') ?: time());
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=5">
<title>Rotman International Student Application</title>
<link rel="stylesheet" href="assets/rotman/form.css?v=<?= rotman_html($cssVer) ?>">
</head>
<body>
<main>
<?php if ($receipt !== ''): ?>
    <div class="form-banner">
        <h1>Application submitted</h1>
        <p>Your Rotman application is pending review.</p>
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
    <div class="form-banner">
        <h1>International Student Application Form</h1>
        <p>Complete the form in English on the original Rotman layout. Surname, given name and email are required. A confirmation is emailed to the student address you provide.</p>
    </div>
    <?php if ($errors): ?>
    <div class="form-errors" role="alert">
        <p>Check the form before submitting.</p>
        <ul><?php foreach (array_unique($errors) as $error): ?><li><?= rotman_html($error) ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <p class="mobile-tip">On phones, swipe sideways if needed — fields stay aligned to the original PDF pages.</p>
    <form method="post" action="rotman-application.php" novalidate>
        <input type="hidden" name="token" value="<?= rotman_html($_SESSION['rotman_form_token']) ?>">
        <div class="rotman-scroll">
        <?php foreach (rotman_form_pages() as $pageNumber => $page):
            $bg = 'assets/rotman/page-' . $pageNumber . '.jpg';
            if (!is_file(__DIR__ . '/' . $bg)) {
                $bg = 'assets/rotman/page-' . $pageNumber . '.png';
            }
        ?>
            <section
                class="rotman-page"
                style="background-image:url('<?= rotman_html($bg) ?>')"
                aria-label="Application page <?= (int) $pageNumber ?>"
            >
                <?php foreach ($page['text'] as $fieldName => $field):
                    $type = $field[4] ?? 'text';
                    $left = rotman_pct_x((float) $field[1]);
                    $top = rotman_pct_y((float) $field[2]);
                    $width = rotman_pct_w((float) $field[3]);
                    $label = (string) $field[0];
                ?>
                <label class="sr-label" for="f_<?= rotman_html($fieldName) ?>"><?= rotman_html($label) ?></label>
                <input
                    class="rf-text"
                    id="f_<?= rotman_html($fieldName) ?>"
                    type="<?= rotman_html($type) ?>"
                    name="fields[<?= rotman_html($fieldName) ?>]"
                    value="<?= rotman_html($values[$fieldName] ?? '') ?>"
                    maxlength="<?= rotman_field_limit($type) ?>"
                    title="<?= rotman_html($label) ?>"
                    autocomplete="off"
                    <?= isset($required[$fieldName]) ? 'required' : '' ?>
                    style="left:<?= $left ?>;top:<?= $top ?>;width:<?= $width ?>;height:<?= $fieldH ?>;"
                >
                <?php endforeach; ?>

                <?php foreach ($page['choices'] as $choiceName => $options):
                    $isSingle = count($options) === 1;
                    foreach ($options as $optValue => $meta):
                        $left = rotman_pct_x((float) $meta[1]);
                        $top = rotman_pct_y((float) $meta[2]);
                        $optLabel = (string) $meta[0];
                        $id = 'c_' . $choiceName . '_' . $optValue;
                ?>
                <label
                    class="rf-choice"
                    for="<?= rotman_html($id) ?>"
                    title="<?= rotman_html($optLabel) ?>"
                    style="left:<?= $left ?>;top:<?= $top ?>;width:<?= $checkSize ?>;height:<?= $checkSize ?>;"
                >
                    <span class="sr-label"><?= rotman_html($optLabel) ?></span>
                    <input
                        id="<?= rotman_html($id) ?>"
                        type="<?= $isSingle ? 'checkbox' : 'radio' ?>"
                        name="fields[<?= rotman_html($choiceName) ?>]"
                        value="<?= rotman_html((string) $optValue) ?>"
                        <?= ($values[$choiceName] ?? '') === $optValue ? 'checked' : '' ?>
                    >
                </label>
                <?php
                    endforeach;
                endforeach;
                ?>
            </section>
        <?php endforeach; ?>
        </div>
        <div class="actions">
            <button type="submit">Submit application</button>
        </div>
    </form>
<?php endif; ?>
</main>
</body>
</html>
