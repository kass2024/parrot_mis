<?php
declare(strict_types=1);
/** @var string $dongseoProgram */
/** @var list<string> $errors */
/** @var array<string,string> $values */
/** @var string $receipt */
/** @var string $receiptEmail */

require_once __DIR__ . '/../helpers/dongseo_forms.php';

$program = dongseo_program($dongseoProgram);
$required = array_fill_keys(dongseo_required_fields($dongseoProgram), true);
$fieldMap = dongseo_field_map($dongseoProgram);
$choiceMap = dongseo_choice_map($dongseoProgram);
$pages = dongseo_form_pages($dongseoProgram);
$cssVer = (string) (@filemtime(__DIR__ . '/../assets/dongseo/form.css') ?: time());
$sessionKey = 'dongseo_' . $dongseoProgram . '_token';
$_SESSION[$sessionKey] ??= bin2hex(random_bytes(32));
$longFields = [
    'mailing_address', 'guardian_address', 'personal_statement', 'study_plan', 'sponsor_address',
    'med_notes', 'prof_known', 'prof_courses', 'prof_comments', 'eval_student_address',
];
$fieldH = dongseo_pct_field_h();
$checkSize = dongseo_pct_check();
$formId = 'dongseoForm_' . $dongseoProgram;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= dongseo_html($program['title']) ?></title>
<link rel="stylesheet" href="assets/dongseo/form.css?v=<?= dongseo_html($cssVer) ?>">
</head>
<body>
<main>
<?php if ($receipt !== ''): ?>
  <div class="form-banner">
    <h1>Application submitted</h1>
    <p>Your <?= dongseo_html($program['short']) ?> application is pending review.</p>
  </div>
  <div class="form-success" role="status">
    <p>Reference number: <strong><?= dongseo_html($receipt) ?></strong></p>
    <?php if ($receiptEmail !== ''): ?>
    <p>A confirmation was sent to <strong><?= dongseo_html($receiptEmail) ?></strong>.</p>
    <?php endif; ?>
    <p>Save your reference number for follow-up.</p>
  </div>
  <p><a class="btn btn-ghost" href="<?= dongseo_html($program['script']) ?>">Start another application</a></p>
<?php else: ?>
  <div class="form-banner">
    <h1><?= dongseo_html($program['title']) ?></h1>
    <p>Dongseo University · International Exchange Center, 47 Jurye-ro, Sasang-gu, Busan, 47011, Republic of Korea. Fill the official form fields below.</p>
  </div>

  <?php if ($errors !== []): ?>
  <div class="form-errors" role="alert">
    <p>Check the form before submitting.</p>
    <ul><?php foreach (array_unique($errors) as $error): ?><li><?= dongseo_html($error) ?></li><?php endforeach; ?></ul>
  </div>
  <?php endif; ?>

  <form method="post" action="<?= dongseo_html($program['script']) ?>" id="<?= dongseo_html($formId) ?>" novalidate>
    <input type="hidden" name="token" value="<?= dongseo_html((string) $_SESSION[$sessionKey]) ?>">

    <div class="layout-pdf" data-layout="pdf">
      <div class="dongseo-scroll">
      <?php
      $namedText = [];
      $namedArea = [];
      $namedChoice = [];
      foreach ($pages as $pageNumber => $page):
        $bg = 'assets/' . $program['assets'] . '/page-' . $pageNumber . '.jpg';
        if (!is_file(__DIR__ . '/../' . $bg)) {
            continue;
        }
      ?>
        <section
          class="dongseo-page"
          style="background-image:url('<?= dongseo_html($bg) ?>')"
          aria-label="Application page <?= (int) $pageNumber ?>"
        >
          <?php foreach ($page['text'] as $fieldName => $field):
            $type = $field[4] ?? 'text';
            $left = dongseo_pct_x((float) $field[1]);
            $top = dongseo_pct_y((float) $field[2]);
            $width = dongseo_pct_w((float) $field[3]);
            $label = (string) $field[0];
            $max = (int) ($fieldMap[$fieldName][2] ?? 200);
            $ownsName = !isset($namedText[$fieldName]);
            $namedText[$fieldName] = true;
          ?>
          <label class="sr-label" for="pdf_<?= dongseo_html($fieldName) ?>_<?= (int) $pageNumber ?>"><?= dongseo_html($label) ?></label>
          <input
            class="rf-text"
            id="pdf_<?= dongseo_html($fieldName) ?>_<?= (int) $pageNumber ?>"
            data-field="<?= dongseo_html($fieldName) ?>"
            type="<?= dongseo_html($type) ?>"
            <?= $ownsName ? 'name="fields[' . dongseo_html($fieldName) . ']"' : '' ?>
            value="<?= dongseo_html($values[$fieldName] ?? '') ?>"
            maxlength="<?= $max ?>"
            title="<?= dongseo_html($label) ?>"
            autocomplete="off"
            <?= $ownsName && isset($required[$fieldName]) ? 'required' : '' ?>
            style="left:<?= $left ?>;top:<?= $top ?>;width:<?= $width ?>;height:<?= $fieldH ?>;"
          >
          <?php endforeach; ?>

          <?php foreach ($page['areas'] ?? [] as $fieldName => $area):
            $left = dongseo_pct_x((float) $area[1]);
            $top = dongseo_pct_y((float) $area[2]);
            $width = dongseo_pct_w((float) $area[3]);
            $height = dongseo_pct_h((float) $area[4]);
            $label = (string) $area[0];
            $max = (int) ($fieldMap[$fieldName][2] ?? 4000);
            $ownsName = !isset($namedArea[$fieldName]);
            $namedArea[$fieldName] = true;
          ?>
          <label class="sr-label" for="pdf_a_<?= dongseo_html($fieldName) ?>_<?= (int) $pageNumber ?>"><?= dongseo_html($label) ?></label>
          <textarea
            class="rf-area"
            id="pdf_a_<?= dongseo_html($fieldName) ?>_<?= (int) $pageNumber ?>"
            data-field="<?= dongseo_html($fieldName) ?>"
            <?= $ownsName ? 'name="fields[' . dongseo_html($fieldName) . ']"' : '' ?>
            maxlength="<?= $max ?>"
            title="<?= dongseo_html($label) ?>"
            style="left:<?= $left ?>;top:<?= $top ?>;width:<?= $width ?>;height:<?= $height ?>;"
          ><?= dongseo_html($values[$fieldName] ?? '') ?></textarea>
          <?php endforeach; ?>

          <?php foreach ($page['choices'] as $choiceName => $options):
            $isSingle = count($options) === 1;
            $ownsChoice = !isset($namedChoice[$choiceName]);
            $namedChoice[$choiceName] = true;
            foreach ($options as $optValue => $meta):
              $left = dongseo_pct_x((float) $meta[1]);
              $top = dongseo_pct_y((float) $meta[2]);
              $optLabel = (string) $meta[0];
              $id = 'pdf_c_' . $choiceName . '_' . $optValue . '_p' . $pageNumber;
          ?>
          <label
            class="rf-choice"
            for="<?= dongseo_html($id) ?>"
            title="<?= dongseo_html($optLabel) ?>"
            style="left:<?= $left ?>;top:<?= $top ?>;width:<?= $checkSize ?>;height:<?= $checkSize ?>;"
          >
            <span class="sr-label"><?= dongseo_html($optLabel) ?></span>
            <input
              id="<?= dongseo_html($id) ?>"
              data-field="<?= dongseo_html($choiceName) ?>"
              type="<?= $isSingle ? 'checkbox' : 'radio' ?>"
              <?= $ownsChoice ? 'name="fields[' . dongseo_html($choiceName) . ']"' : '' ?>
              value="<?= dongseo_html((string) $optValue) ?>"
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
        <div class="mobile-brand-text">
          <h2>Dongseo University</h2>
          <p>International Exchange Center · <?= dongseo_html($program['short']) ?></p>
        </div>
      </div>
      <?php foreach (dongseo_sections($dongseoProgram) as $section): ?>
      <section class="m-section">
        <h3><?= dongseo_html($section['title']) ?></h3>
        <?php if (!empty($section['hint'])): ?>
        <p class="hint"><?= dongseo_html((string) $section['hint']) ?></p>
        <?php endif; ?>

        <?php if ($section['choices'] !== []): ?>
        <div class="m-choices" role="group" aria-label="<?= dongseo_html($section['title']) ?> options">
          <?php foreach ($section['choices'] as $choiceName):
            if (!isset($choiceMap[$choiceName])) {
                continue;
            }
            $options = $choiceMap[$choiceName];
            $isSingle = count($options) === 1;
            foreach ($options as $optValue => $optLabel):
              $id = 'm_c_' . $choiceName . '_' . $optValue;
          ?>
          <label class="m-choice" for="<?= dongseo_html($id) ?>">
            <input
              id="<?= dongseo_html($id) ?>"
              data-field="<?= dongseo_html($choiceName) ?>"
              type="<?= $isSingle ? 'checkbox' : 'radio' ?>"
              name="fields[<?= dongseo_html($choiceName) ?>]"
              value="<?= dongseo_html((string) $optValue) ?>"
              <?= ($values[$choiceName] ?? '') === $optValue ? 'checked' : '' ?>
            >
            <span><?= dongseo_html($optLabel) ?></span>
          </label>
          <?php endforeach; endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($section['fields'] !== []): ?>
        <div class="m-grid">
          <?php foreach ($section['fields'] as $fieldName):
            if (!isset($fieldMap[$fieldName])) {
                continue;
            }
            [$label, $type] = $fieldMap[$fieldName];
            $max = (int) ($fieldMap[$fieldName][2] ?? 200);
            $isLong = in_array($fieldName, $longFields, true) || $type === 'textarea';
          ?>
          <div class="m-field<?= $isLong ? ' full' : '' ?>">
            <label for="m_<?= dongseo_html($fieldName) ?>"><?= dongseo_html($label) ?><?= isset($required[$fieldName]) ? ' *' : '' ?></label>
            <?php if ($type === 'textarea' || in_array($fieldName, ['personal_statement', 'study_plan', 'prof_comments', 'med_notes', 'prof_known', 'prof_courses'], true)): ?>
            <textarea
              id="m_<?= dongseo_html($fieldName) ?>"
              data-field="<?= dongseo_html($fieldName) ?>"
              name="fields[<?= dongseo_html($fieldName) ?>]"
              rows="<?= in_array($fieldName, ['personal_statement', 'study_plan', 'prof_comments'], true) ? 8 : 3 ?>"
              maxlength="<?= $max ?>"
            ><?= dongseo_html($values[$fieldName] ?? '') ?></textarea>
            <?php else: ?>
            <input
              id="m_<?= dongseo_html($fieldName) ?>"
              data-field="<?= dongseo_html($fieldName) ?>"
              type="<?= dongseo_html($type === 'textarea' ? 'text' : $type) ?>"
              name="fields[<?= dongseo_html($fieldName) ?>]"
              value="<?= dongseo_html($values[$fieldName] ?? '') ?>"
              maxlength="<?= $max ?>"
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
      <button type="submit" class="btn btn-green">Submit application</button>
    </div>
  </form>
  <script>
  (function () {
    var form = document.getElementById(<?= json_encode($formId) ?>);
    if (!form) return;
    var mq = window.matchMedia('(max-width: 767px)');

    function isMobile() { return mq.matches; }

    function setDisabled(root, disabled) {
      root.querySelectorAll('input, textarea, select').forEach(function (el) {
        el.disabled = disabled;
        if (disabled) el.removeAttribute('required');
        else if (el.dataset.required === '1') el.setAttribute('required', 'required');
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
      if (isMobile()) syncFrom(pdf, mobile);
      else syncFrom(mobile, pdf);
      activateLayout();
    };
    if (mq.addEventListener) mq.addEventListener('change', onChange);
    else if (mq.addListener) mq.addListener(onChange);

    form.addEventListener('input', function (e) {
      var src = e.target;
      if (!src || !src.getAttribute) return;
      var name = src.getAttribute('data-field');
      if (!name) return;
      var root = form.querySelector(isMobile() ? '[data-layout="mobile"]' : '[data-layout="pdf"]');
      if (!root) return;
      if (src.type === 'radio' || src.type === 'checkbox') {
        if (!src.checked) return;
        root.querySelectorAll('[data-field="' + name + '"]').forEach(function (dst) {
          if (dst === src) return;
          if (dst.type === 'radio' || dst.type === 'checkbox') dst.checked = dst.value === src.value;
        });
        return;
      }
      root.querySelectorAll('[data-field="' + name + '"]').forEach(function (dst) {
        if (dst === src) return;
        if (dst.type !== 'radio' && dst.type !== 'checkbox') dst.value = src.value;
      });
    });

    form.addEventListener('submit', function () { activateLayout(); });
  })();
  </script>
<?php endif; ?>
</main>
</body>
</html>
