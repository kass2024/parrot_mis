<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/helpers/eterna_application.php';

$_SESSION['eterna_application_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['eterna_application_token'];
$values = eterna_application_values($_POST);
$error = '';
$receipt = isset($_GET['submitted']) && $_SERVER['REQUEST_METHOD'] === 'GET'
    ? (string) ($_SESSION['eterna_application_receipt'] ?? '') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $documents = [];
    $storage = eterna_application_storage_dir();
    try {
        if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new InvalidArgumentException('The uploads exceeded the request limit. Try smaller files or submit without attachments.');
        }
        $postedToken = $_POST['token'] ?? null;
        if (!is_string($postedToken) || !hash_equals($token, $postedToken)) {
            throw new InvalidArgumentException('Your form session expired. Review your answers and submit again.');
        }
        eterna_application_validate($values);
        if (($_POST['consent'] ?? null) !== '1') {
            throw new InvalidArgumentException('Confirm that Parrot Canada may contact you about this application.');
        }

        require __DIR__ . '/db.php';
        foreach (ETERNA_APPLICATION_DOCUMENTS as $kind) {
            $filename = edu_mandate_store_document($kind, $_FILES[$kind] ?? [], $storage);
            if ($filename !== '') {
                $documents[$kind] = $filename;
            }
        }
        $reference = 'ETR-' . strtoupper(bin2hex(random_bytes(8)));
        $conn->execute_query(
            'INSERT INTO eterna_applications (reference_id, full_name, email, course, form_data, documents) VALUES (?, ?, ?, ?, ?, ?)',
            [$reference, $values['full_name'], $values['email'], $values['course'],
                json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), json_encode($documents, JSON_THROW_ON_ERROR)]
        );
        $_SESSION['eterna_application_receipt'] = $reference;
        unset($_SESSION['eterna_application_token']);
        header('Location: eterna-application.php?submitted=1', true, 303);
        exit;
    } catch (InvalidArgumentException $problem) {
        http_response_code(422);
        $error = $problem->getMessage();
    } catch (Throwable $problem) {
        http_response_code(503);
        error_log('Eterna application submission failed (' . $problem->getCode() . ')');
        $error = 'We could not save your application. Please try again.';
    }
    foreach ($documents as $filename) {
        unlink($storage . '/' . $filename);
    }
}
session_write_close();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= edu_mandate_html(ETERNA_APPLICATION_TITLE) ?> | Application</title>
    <link rel="stylesheet" href="assets/edu-mandate/form.css?v=5">
    <style>
        textarea { display: block; width: 100%; margin-top: 5px; padding: 8px 11px; border: 1px solid #aebfb4; border-radius: 7px; color: inherit; font: inherit; resize: vertical; }
        .application-consent { display: flex; gap: 9px; align-items: flex-start; }
        .application-consent input { width: 19px; min-height: 19px; margin-top: 2px; flex: 0 0 19px; accent-color: var(--green); }
    </style>
</head>
<body>
<main class="mandate-shell mandate-public">
    <header class="mandate-header">
        <h1><?= edu_mandate_html(ETERNA_APPLICATION_TITLE) ?></h1>
        <p>Short course application · Parrot Canada Visa Consultant</p>
    </header>
    <?php if ($receipt !== ''): ?>
        <section class="receipt panel" role="status">
            <h2>Application received</h2>
            <p>Keep your reference number <strong><?= edu_mandate_html($receipt) ?></strong>. Parrot Canada will review your application.</p>
            <a class="button secondary" href="eterna-application.php">Start another application</a>
        </section>
    <?php else: ?>
        <form class="mandate-layout" method="post" action="eterna-application.php" enctype="multipart/form-data">
            <input type="hidden" name="token" value="<?= edu_mandate_html($token) ?>">
            <?php if ($error !== ''): ?><p class="error" role="alert"><?= edu_mandate_html($error) ?></p><?php endif; ?>
            <?php foreach (['Student information' => ['full_name', 'email', 'phone', 'residence'], 'Course and education' => ['course', 'intake', 'qualification', 'notes']] as $section => $keys): ?>
                <section class="panel">
                    <h2><?= $section ?></h2>
                    <div class="fields">
                        <?php foreach ($keys as $name): ?>
                            <?php [$label, $type, $limit, $autocomplete, $required] = ETERNA_APPLICATION_FIELDS[$name]; ?>
                            <label for="<?= $name ?>"<?= $type === 'textarea' ? ' class="wide"' : '' ?>>
                                <?= $label ?><?= $required ? '' : ' <span class="optional">Optional</span>' ?>
                                <?php if ($type === 'textarea'): ?>
                                    <textarea id="<?= $name ?>" name="<?= $name ?>" rows="3" maxlength="<?= $limit ?>"><?= edu_mandate_html($values[$name]) ?></textarea>
                                <?php else: ?>
                                    <input id="<?= $name ?>" name="<?= $name ?>" type="<?= $type ?>" maxlength="<?= $limit ?>" autocomplete="<?= $autocomplete ?>" value="<?= edu_mandate_html($values[$name]) ?>"<?= $required ? ' required' : '' ?>>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            <section class="panel">
                <h2>Supporting documents <span class="optional">Optional</span></h2>
                <p class="hint" id="file-help">PDF, JPG, PNG, DOC or DOCX. Up to 8 MB per file.</p>
                <div class="document-list">
                    <?php foreach (ETERNA_APPLICATION_DOCUMENTS as $kind): ?>
                        <div class="document-row">
                            <label for="<?= $kind ?>"><?= EDU_MANDATE_DOCUMENTS[$kind][0] ?></label>
                            <input id="<?= $kind ?>" type="file" name="<?= $kind ?>" aria-describedby="file-help" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <section class="panel submit-panel">
                <label class="application-consent">
                    <input type="checkbox" name="consent" value="1" required<?= ($_POST['consent'] ?? null) === '1' ? ' checked' : '' ?>>
                    I confirm my information is accurate and agree that Parrot Canada may contact me about this application.
                </label>
                <button class="button" type="submit">Submit application</button>
            </section>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
