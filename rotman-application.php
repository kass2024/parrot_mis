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
$fieldMap = rotman_html_field_map();
$choiceMap = rotman_html_choice_map();
$fieldH = rotman_pct_field_h();
$checkSize = rotman_pct_check();
$cssVer = (string) (@filemtime(__DIR__ . '/assets/rotman/form.css') ?: time());
$longFields = ['home_street', 'host_street', 'custodian_street', 'medical_details', 'learning_details', 'agency_street'];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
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
        <p>Complete the form in English. Surname, given name and email are required. A confirmation is emailed to the student address you provide.</p>
    </div>
    <?php if ($errors): ?>
    <div class="form-errors" role="alert">
        <p>Check the form before submitting.</p>
        <ul><?php foreach (array_unique($errors) as $error): ?><li><?= rotman_html($error) ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <form method="post" action="rotman-application.php" id="rotmanForm" novalidate>
        <input type="hidden" name="token" value="<?= rotman_html($_SESSION['rotman_form_token']) ?>">

        <div class="layout-pdf" data-layout="pdf">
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
                    <label class="sr-label" for="pdf_<?= rotman_html($fieldName) ?>"><?= rotman_html($label) ?></label>
                    <input
                        class="rf-text"
                        id="pdf_<?= rotman_html($fieldName) ?>"
                        data-field="<?= rotman_html($fieldName) ?>"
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
                            $id = 'pdf_c_' . $choiceName . '_' . $optValue;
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
                            data-field="<?= rotman_html($choiceName) ?>"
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
        </div>

        <div class="layout-mobile" data-layout="mobile">
            <div class="mobile-brand">
                <?php
                $logoSrc = is_file(__DIR__ . '/assets/rotman/logo.png')
                    ? 'assets/rotman/logo.png'
                    : (is_file(__DIR__ . '/assets/rotman/logo.jpg') ? 'assets/rotman/logo.jpg' : '');
                $logoVer = $logoSrc !== '' ? (string) (@filemtime(__DIR__ . '/' . $logoSrc) ?: time()) : '';
                ?>
                <?php if ($logoSrc !== ''): ?>
                <img class="mobile-logo" src="<?= rotman_html($logoSrc) ?>?v=<?= rotman_html($logoVer) ?>" alt="Rotman Arts &amp; Science School crest" width="72" height="72">
                <?php endif; ?>
                <div class="mobile-brand-text">
                    <h2>Rotman Arts &amp; Science School</h2>
                    <p>130 Racco Parkway, Thornhill, Ontario, L4J 8X9</p>
                </div>
            </div>
            <?php foreach (rotman_html_sections() as $section): ?>
            <section class="m-section">
                <h3><?= rotman_html($section['title']) ?></h3>
                <?php if (!empty($section['hint'])): ?>
                <p class="hint"><?= rotman_html((string) $section['hint']) ?></p>
                <?php endif; ?>

                <?php if ($section['choices'] !== []): ?>
                <div class="m-choices" role="group" aria-label="<?= rotman_html($section['title']) ?> options">
                    <?php foreach ($section['choices'] as $choiceName):
                        if (!isset($choiceMap[$choiceName])) {
                            continue;
                        }
                        $options = $choiceMap[$choiceName];
                        $isSingle = count($options) === 1;
                        foreach ($options as $optValue => $optLabel):
                            $id = 'm_c_' . $choiceName . '_' . $optValue;
                    ?>
                    <label class="m-choice" for="<?= rotman_html($id) ?>">
                        <input
                            id="<?= rotman_html($id) ?>"
                            data-field="<?= rotman_html($choiceName) ?>"
                            type="<?= $isSingle ? 'checkbox' : 'radio' ?>"
                            name="fields[<?= rotman_html($choiceName) ?>]"
                            value="<?= rotman_html((string) $optValue) ?>"
                            <?= ($values[$choiceName] ?? '') === $optValue ? 'checked' : '' ?>
                        >
                        <span><?= rotman_html($optLabel) ?></span>
                    </label>
                    <?php
                        endforeach;
                    endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if ($section['fields'] !== []): ?>
                <div class="m-grid">
                    <?php foreach ($section['fields'] as $fieldName):
                        if (!isset($fieldMap[$fieldName])) {
                            continue;
                        }
                        [$label, $type] = $fieldMap[$fieldName];
                        $isLong = in_array($fieldName, $longFields, true);
                    ?>
                    <div class="m-field<?= $isLong ? ' full' : '' ?>">
                        <label for="m_<?= rotman_html($fieldName) ?>"><?= rotman_html($label) ?><?= isset($required[$fieldName]) ? ' *' : '' ?></label>
                        <?php if (in_array($fieldName, ['medical_details', 'learning_details'], true)): ?>
                        <textarea
                            id="m_<?= rotman_html($fieldName) ?>"
                            data-field="<?= rotman_html($fieldName) ?>"
                            name="fields[<?= rotman_html($fieldName) ?>]"
                            rows="3"
                            maxlength="<?= rotman_field_limit('text') ?>"
                        ><?= rotman_html($values[$fieldName] ?? '') ?></textarea>
                        <?php else: ?>
                        <input
                            id="m_<?= rotman_html($fieldName) ?>"
                            data-field="<?= rotman_html($fieldName) ?>"
                            type="<?= rotman_html($type) ?>"
                            name="fields[<?= rotman_html($fieldName) ?>]"
                            value="<?= rotman_html($values[$fieldName] ?? '') ?>"
                            maxlength="<?= rotman_field_limit($type) ?>"
                            autocomplete="off"
                            <?= isset($required[$fieldName]) ? 'required' : '' ?>
                        >
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </section>
            <?php endforeach; ?>
        </div>

        <div class="actions">
            <button type="submit">Submit application</button>
        </div>
    </form>
    <script>
    (function () {
      var form = document.getElementById('rotmanForm');
      if (!form) return;
      var mq = window.matchMedia('(max-width: 767px)');

      function isMobile() {
        return mq.matches;
      }

      function setDisabled(root, disabled) {
        root.querySelectorAll('input, textarea, select').forEach(function (el) {
          el.disabled = disabled;
          if (disabled) {
            el.removeAttribute('required');
          } else if (el.dataset.required === '1') {
            el.setAttribute('required', 'required');
          }
        });
      }

      form.querySelectorAll('[required]').forEach(function (el) {
        el.dataset.required = '1';
      });

      function activateLayout() {
        var pdf = form.querySelector('[data-layout="pdf"]');
        var mobile = form.querySelector('[data-layout="mobile"]');
        if (!pdf || !mobile) return;
        var useMobile = isMobile();
        setDisabled(pdf, useMobile);
        setDisabled(mobile, !useMobile);
      }

      function syncFrom(sourceRoot, targetRoot) {
        sourceRoot.querySelectorAll('[data-field]').forEach(function (src) {
          var name = src.getAttribute('data-field');
          if (!name) return;
          if (src.type === 'radio' || src.type === 'checkbox') {
            if (!src.checked) return;
            targetRoot.querySelectorAll('[data-field="' + name + '"]').forEach(function (dst) {
              if (dst.type === 'radio' || dst.type === 'checkbox') {
                dst.checked = dst.value === src.value;
              }
            });
            return;
          }
          targetRoot.querySelectorAll('[data-field="' + name + '"]').forEach(function (dst) {
            if (dst.type !== 'radio' && dst.type !== 'checkbox') {
              dst.value = src.value;
            }
          });
        });
      }

      activateLayout();
      var onChange = function () {
        var pdf = form.querySelector('[data-layout="pdf"]');
        var mobile = form.querySelector('[data-layout="mobile"]');
        if (!pdf || !mobile) return;
        if (isMobile()) {
          syncFrom(pdf, mobile);
        } else {
          syncFrom(mobile, pdf);
        }
        activateLayout();
      };
      if (mq.addEventListener) mq.addEventListener('change', onChange);
      else if (mq.addListener) mq.addListener(onChange);

      form.addEventListener('submit', function () {
        activateLayout();
      });
    })();
    </script>
<?php endif; ?>
</main>
</body>
</html>
