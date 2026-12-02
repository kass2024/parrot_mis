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
$cssVer = (string) (@filemtime(__DIR__ . '/../assets/dongseo/form.css') ?: time());
$sessionKey = 'dongseo_' . $dongseoProgram . '_token';
$_SESSION[$sessionKey] ??= bin2hex(random_bytes(32));
$longFields = [
    'mailing_address', 'guardian_address', 'personal_statement', 'study_plan', 'sponsor_address',
    'med_notes', 'prof_known', 'prof_courses', 'prof_comments', 'eval_student_address',
];
$assetDir = __DIR__ . '/../assets/' . $program['assets'];
$pageImages = [];
if (is_dir($assetDir)) {
    for ($i = 1; $i <= 12; $i++) {
        $rel = 'assets/' . $program['assets'] . '/page-' . $i . '.jpg';
        if (is_file(__DIR__ . '/../' . $rel)) {
            $pageImages[] = $rel;
        }
    }
}

/**
 * @param array<string,string> $values
 * @param array<string,true> $required
 * @param array<string,array{0:string,1:string,2?:int}> $fieldMap
 * @param list<string> $longFields
 */
if (!function_exists('dongseo_render_field')) {
function dongseo_render_field(string $name, array $values, array $required, array $fieldMap, array $longFields): void
{
    if (!isset($fieldMap[$name])) {
        return;
    }
    [$label, $type] = $fieldMap[$name];
    $max = (int) ($fieldMap[$name][2] ?? 200);
    $isLong = in_array($name, $longFields, true) || $type === 'textarea';
    $isTextarea = $type === 'textarea' || in_array($name, [
        'personal_statement', 'study_plan', 'prof_comments', 'med_notes', 'prof_known', 'prof_courses',
    ], true);
    $span = $isLong ? ' full' : '';
    ?>
    <div class="m-field<?= $span ?>">
      <label for="f_<?= dongseo_html($name) ?>">
        <?= dongseo_html($label) ?><?= isset($required[$name]) ? ' <span class="req">*</span>' : '' ?>
      </label>
      <?php if ($isTextarea): ?>
      <textarea
        id="f_<?= dongseo_html($name) ?>"
        name="fields[<?= dongseo_html($name) ?>]"
        rows="<?= in_array($name, ['personal_statement', 'study_plan', 'prof_comments'], true) ? 8 : 3 ?>"
        maxlength="<?= $max ?>"
      ><?= dongseo_html($values[$name] ?? '') ?></textarea>
      <?php else: ?>
      <input
        id="f_<?= dongseo_html($name) ?>"
        type="<?= dongseo_html($type === 'textarea' ? 'text' : $type) ?>"
        name="fields[<?= dongseo_html($name) ?>]"
        value="<?= dongseo_html($values[$name] ?? '') ?>"
        maxlength="<?= $max ?>"
        autocomplete="off"
        <?= isset($required[$name]) ? 'required' : '' ?>
      >
      <?php endif; ?>
    </div>
    <?php
}
}

/**
 * @param array<string,string> $values
 * @param array<string,array<string,string>> $choiceMap
 */
if (!function_exists('dongseo_render_choices')) {
function dongseo_render_choices(string $choiceName, array $values, array $choiceMap, bool $inline = true): void
{
    if (!isset($choiceMap[$choiceName])) {
        return;
    }
    $options = $choiceMap[$choiceName];
    $isSingle = count($options) === 1;
    ?>
    <div class="m-choices<?= $inline ? ' inline' : '' ?>" role="group">
      <?php foreach ($options as $optValue => $optLabel):
        $id = 'c_' . $choiceName . '_' . $optValue;
      ?>
      <label class="m-choice" for="<?= dongseo_html($id) ?>">
        <input
          id="<?= dongseo_html($id) ?>"
          type="<?= $isSingle ? 'checkbox' : 'radio' ?>"
          name="fields[<?= dongseo_html($choiceName) ?>]"
          value="<?= dongseo_html((string) $optValue) ?>"
          <?= ($values[$choiceName] ?? '') === $optValue ? 'checked' : '' ?>
        >
        <span><?= dongseo_html($optLabel) ?></span>
      </label>
      <?php endforeach; ?>
    </div>
    <?php
}
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= dongseo_html($program['title']) ?></title>
<link rel="stylesheet" href="assets/dongseo/form.css?v=<?= dongseo_html($cssVer) ?>">
</head>
<body>
<main>
<?php if ($receipt !== ''): ?>
  <div class="form-banner">
    <p class="eyebrow">Dongseo University</p>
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
    <p class="eyebrow">Dongseo University · International Exchange Center</p>
    <h1><?= dongseo_html($program['title']) ?></h1>
    <p>Complete every section to match the official paper form. Works on phone, tablet, and desktop.</p>
  </div>

  <?php if ($pageImages !== []): ?>
  <div class="ref-strip" aria-label="Original form page previews">
    <?php foreach ($pageImages as $idx => $img): ?>
    <a href="<?= dongseo_html($img) ?>" target="_blank" rel="noopener">
      <img src="<?= dongseo_html($img) ?>" alt="Original page <?= (int) ($idx + 1) ?>" loading="lazy">
      <span>Page <?= (int) ($idx + 1) ?></span>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <p class="progress-note">Tip: fill one section at a time. Required fields are marked with <span class="req">*</span>.</p>

  <?php if ($errors !== []): ?>
  <div class="form-errors" role="alert">
    <p>Check the form before submitting.</p>
    <ul><?php foreach (array_unique($errors) as $error): ?><li><?= dongseo_html($error) ?></li><?php endforeach; ?></ul>
  </div>
  <?php endif; ?>

  <form method="post" action="<?= dongseo_html($program['script']) ?>" novalidate>
    <input type="hidden" name="token" value="<?= dongseo_html((string) $_SESSION[$sessionKey]) ?>">

    <section class="m-section">
      <h3>1. Semester applying for</h3>
      <p class="hint">Deadlines: Fall (May 31) · Spring (November 30)</p>
      <?php dongseo_render_choices('semester', $values, $choiceMap); ?>
      <div class="m-grid">
        <?php dongseo_render_field('year_applying', $values, $required, $fieldMap, $longFields); ?>
      </div>
    </section>

    <section class="m-section">
      <h3>2. Personal information</h3>
      <p class="hint"><?= $dongseoProgram === 'graduate' ? 'Complete in English, Japanese, or Korean.' : 'Complete in English or Korean.' ?></p>
      <div class="m-grid">
        <?php foreach (['en_last', 'en_first', 'en_middle', 'native_last', 'native_first', 'native_middle'] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
      <p class="hint" style="margin-top:12px">Sex<?= $dongseoProgram === 'graduate' ? ' &amp; marital status' : '' ?></p>
      <?php dongseo_render_choices('sex', $values, $choiceMap); ?>
      <?php if ($dongseoProgram === 'graduate') {
          dongseo_render_choices('marital', $values, $choiceMap);
      } ?>
      <div class="m-grid">
        <?php foreach (['birth_date', 'passport', 'nationality', 'mailing_address', 'zip_code', 'home_phone', 'cellular', 'email', 'korea_phone', 'korean_level', 'first_language'] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
    </section>

    <section class="m-section">
      <h3>3. Emergency contact (guardian)</h3>
      <?php dongseo_render_choices('guardian_rel', $values, $choiceMap); ?>
      <div class="m-grid">
        <?php foreach (['guardian_other', 'guardian_name', 'guardian_nationality', 'guardian_birth', 'guardian_address', 'guardian_phone'] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
    </section>

    <section class="m-section">
      <h3>4. Academic programs</h3>
      <?php if ($dongseoProgram === 'language'): ?>
        <?php dongseo_render_choices('program_category', $values, $choiceMap); ?>
        <div class="m-grid">
          <?php foreach (['study_from', 'study_to'] as $f) {
              dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
          } ?>
        </div>
      <?php else: ?>
        <?php dongseo_render_choices('degree_type', $values, $choiceMap); ?>
        <div class="m-grid">
          <?php foreach (['degree_other', 'grad_school', 'grad_major'] as $f) {
              dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
          } ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="m-section">
      <h3>5. Educational history — secondary</h3>
      <p class="hint">List institutions beginning with the first year of secondary school. Do not abbreviate.</p>
      <div class="school-stack">
        <?php for ($i = 1; $i <= 3; $i++): ?>
        <div class="school-card">
          <h4>Secondary school <?= $i ?></h4>
          <div class="m-grid">
            <?php foreach (["sec{$i}_name", "sec{$i}_from", "sec{$i}_to", "sec{$i}_address", "sec{$i}_degree", "sec{$i}_phone", "sec{$i}_fax"] as $f) {
                dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
            } ?>
          </div>
        </div>
        <?php endfor; ?>
      </div>
    </section>

    <section class="m-section">
      <h3>6. Educational history — post-secondary</h3>
      <p class="hint"><?= $dongseoProgram === 'graduate'
        ? 'GPA and converted scores are required for graduate applications.'
        : 'Include undergraduate and graduate studies if any.' ?></p>
      <div class="school-stack">
        <?php for ($i = 1; $i <= 3; $i++):
          $psFields = ["ps{$i}_name", "ps{$i}_from", "ps{$i}_to", "ps{$i}_address", "ps{$i}_degree", "ps{$i}_phone", "ps{$i}_fax"];
          if ($dongseoProgram === 'graduate') {
              $psFields[] = "ps{$i}_gpa";
              $psFields[] = "ps{$i}_converted";
          }
        ?>
        <div class="school-card">
          <h4>Post-secondary <?= $i ?></h4>
          <div class="m-grid">
            <?php foreach ($psFields as $f) {
                dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
            } ?>
          </div>
        </div>
        <?php endfor; ?>
      </div>
    </section>

    <section class="m-section">
      <h3>7. On-campus housing</h3>
      <p class="hint">Do you plan to live in a campus dormitory?</p>
      <?php dongseo_render_choices('dormitory', $values, $choiceMap, false); ?>
    </section>

    <section class="m-section">
      <h3>8. Personal statement</h3>
      <p class="hint">Write 250–500 words so we may understand you better.</p>
      <div class="m-grid">
        <?php dongseo_render_field('personal_statement', $values, $required, $fieldMap, $longFields); ?>
        <?php dongseo_render_field('signature_name', $values, $required, $fieldMap, $longFields); ?>
        <?php dongseo_render_field('signature_date', $values, $required, $fieldMap, $longFields); ?>
      </div>
    </section>

    <?php if ($dongseoProgram === 'graduate'): ?>
    <section class="m-section">
      <h3>9. Professor evaluation — applicant</h3>
      <p class="hint">Fill student details, then ask a professor to complete the remainder.</p>
      <div class="m-grid">
        <?php foreach (['eval_student_name', 'eval_student_birth', 'eval_student_gender', 'eval_student_address', 'eval_student_school'] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
    </section>
    <section class="m-section">
      <h3>10. Professor evaluation — professor</h3>
      <div class="m-grid">
        <?php foreach ([
            'prof_name', 'prof_school', 'prof_department', 'prof_major', 'prof_address',
            'prof_phone', 'prof_fax', 'prof_email', 'prof_known', 'prof_courses',
            'prof_comments', 'prof_signature', 'prof_date',
        ] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
    </section>
    <section class="m-section">
      <h3>11. Study plan</h3>
      <p class="hint">State your further academic plans at Dongseo University.</p>
      <div class="m-grid">
        <?php dongseo_render_field('study_plan', $values, $required, $fieldMap, $longFields); ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="m-section">
      <h3><?= $dongseoProgram === 'graduate' ? '12' : '9' ?>. Financial affidavit — applicant</h3>
      <?php dongseo_render_choices('fin_sex', $values, $choiceMap); ?>
      <div class="m-grid">
        <?php foreach ([
            'fin_en_last', 'fin_en_first', 'fin_en_middle', 'fin_native_last', 'fin_native_first',
            'fin_birth', 'fin_school', 'fin_grad_date',
        ] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
    </section>

    <section class="m-section">
      <h3><?= $dongseoProgram === 'graduate' ? '13' : '10' ?>. Financial affidavit — sponsor</h3>
      <p class="hint">Sponsor certifies full financial responsibility for education and living expenses.</p>
      <?php dongseo_render_choices('sponsor_sex', $values, $choiceMap); ?>
      <div class="m-grid">
        <?php foreach ([
            'sponsor_en_last', 'sponsor_en_first', 'sponsor_en_middle',
            'sponsor_native_last', 'sponsor_native_first', 'sponsor_relation', 'sponsor_occupation',
            'sponsor_address', 'sponsor_zip', 'sponsor_phone', 'sponsor_cellular',
            'sponsor_signature', 'sponsor_date',
        ] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
    </section>

    <section class="m-section">
      <h3><?= $dongseoProgram === 'graduate' ? '14' : '11' ?>. Medical check-up report</h3>
      <p class="hint">TDP and MMR are mandatory before coming to DSU.</p>
      <?php dongseo_render_choices('med_sex', $values, $choiceMap); ?>
      <p class="hint">TDP vaccination history</p>
      <?php dongseo_render_choices('tdp_history', $values, $choiceMap); ?>
      <p class="hint">MMR vaccination history</p>
      <?php dongseo_render_choices('mmr_history', $values, $choiceMap); ?>
      <div class="m-grid">
        <?php foreach (['med_name', 'med_birth', 'med_nationality', 'med_notes', 'med_physician', 'med_date'] as $f) {
            dongseo_render_field($f, $values, $required, $fieldMap, $longFields);
        } ?>
      </div>
    </section>

    <div class="actions">
      <button type="submit" class="btn btn-green">Submit application</button>
    </div>
  </form>
<?php endif; ?>
</main>
</body>
</html>
