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
                $stmt->execute([$reference, $values['given_name'], $values['surname'], $values['email'], $payload]);
                $_SESSION['rotman_receipt'] = $reference;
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
$receipt = isset($_GET['submitted']) && $_SERVER['REQUEST_METHOD'] === 'GET' ? ($_SESSION['rotman_receipt'] ?? '') : '';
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
<?php if ($receipt !== ''): ?>
    <h1>Application submitted</h1>
    <p>Your Rotman application is pending review. Save your reference number <strong><?= rotman_html($receipt) ?></strong>.</p>
    <p><a href="rotman-application.php">Start another application</a></p>
<?php else: ?>
    <h1 class="sr-only">Rotman Arts &amp; Science School International Student Application</h1>
    <p class="form-note">Complete the form in English. The student’s surname, given name and email are required. Approved applications are emailed to the designated admissions reviewer.</p>
    <?php if ($errors): ?>
    <div class="form-errors" role="alert">
        <p>Check the form before submitting.</p>
        <ul><?php foreach (array_unique($errors) as $error): ?><li><?= rotman_html($error) ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <form method="post" action="rotman-application.php">
        <input type="hidden" name="token" value="<?= rotman_html($_SESSION['rotman_form_token']) ?>">
        <?php foreach (rotman_form_pages() as $number => $page): ?>
        <section class="page-scroll" aria-label="Application page <?= $number ?>">
            <div class="pdf-page">
                <img src="assets/rotman/page-<?= $number ?>.png" alt="" width="1191" height="1685" draggable="false">
                <?php foreach ($page['text'] as $name => $field):
                    [$label, $x, $y, $width] = $field;
                    $type = $field[4] ?? 'text';
                    $required = in_array($name, rotman_required_fields(), true);
                ?>
                <input class="pdf-text" type="<?= $type ?>" name="fields[<?= $name ?>]"
                    aria-label="<?= rotman_html($label) ?>" maxlength="<?= rotman_field_limit($type) ?>"
                    value="<?= rotman_html($values[$name] ?? '') ?>" <?= $required ? 'required' : '' ?>
                    style="left:<?= $x * 100 / ROTMAN_PAGE_WIDTH ?>%;top:<?= $y * 100 / ROTMAN_PAGE_HEIGHT ?>%;width:<?= $width * 100 / ROTMAN_PAGE_WIDTH ?>%">
                <?php endforeach; ?>
                <?php foreach ($page['choices'] as $name => $options): ?>
                    <?php foreach ($options as $value => [$label, $x, $y]): ?>
                    <input class="pdf-choice" type="<?= count($options) === 1 ? 'checkbox' : 'radio' ?>"
                        name="fields[<?= $name ?>]" value="<?= $value ?>" aria-label="<?= rotman_html($label) ?>"
                        <?= ($values[$name] ?? '') === $value ? 'checked' : '' ?>
                        style="left:<?= $x * 100 / ROTMAN_PAGE_WIDTH ?>%;top:<?= $y * 100 / ROTMAN_PAGE_HEIGHT ?>%">
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
        <button type="submit">Submit application</button>
    </form>
<?php endif; ?>
</main>
</body>
</html>
